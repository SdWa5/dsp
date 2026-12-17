<?php

namespace App\Dcx;

use App\Bridge\BridgeApi;
use App\Bridge\BridgeException;
use App\Protocol\Scale;

/**
 * A DCX2496 as a further DSP of a tuning session (App\Tuning\DspSet): it answers state, status, history and refresh
 * like a bridge, in the output schema of the 8x8, so the session's steps address its six outputs as "dsp2:out1"
 * and so on. It talks to the device itself on every request, there is no daemon and no queue.
 *
 * Mapping of an 8x8 output (raw values) to the DCX2496:
 * gain (-60..+12 dB) ↔ gain (-15..+15 dB, shown clamped to +12); mute ↔ mute; phase ↔ polarity; delay (samples at
 * 48 kHz) ↔ delay on + long delay (cm) + short delay (mm) at the device's speed of sound; hpf/lpf freq (8x8 index)
 * ↔ nearest DCX frequency, slope ↔ filter type (BW/BL/LK -6..-48 that the DCX has); eq_bypass ↔ not "EQ on";
 * peq.n (9 bands) ↔ EQ n+1: gain (±12 shown, ±15 on the device), freq and q to the nearest DCX value, type Peak ↔
 * Bandpass, Low Shelf and High Shelf ↔ shelving; a band is active while n < "EQ number", so only the last bands
 * can be bypassed. Anything else (routing, compressor, names) is refused.
 *
 * The state adds "dcx": the two dump parts in hex with their hash and every native value, so a per-DSP backup of
 * a session restores with `sdwa5-dsp:dcx restore`. The mapping loses values (gain above +12 dB, frequencies
 * between the 8x8's), so revert() puts paths back from such a native backup instead of through the schema. A write
 * that does not read back right is undone natively before the error goes up.
 */
final class DcxBridge implements BridgeApi
{
    /** 8x8 slope index (Labels::SLOPES) => DCX crossover filter */
    public const SLOPES = [0 => 'off', 1 => 'but6', 3 => 'but12', 4 => 'bes12', 5 => 'lr12', 6 => 'but18', 8 => 'but24', 9 => 'bes24', 10 => 'lr24', 18 => 'but48', 20 => 'lr48'];
    /** 8x8 PEQ type (Labels::PEQ_TYPES) => DCX EQ type */
    public const PEQ_TYPES = [0 => 'Bandpass', 1 => 'Low Shelv', 2 => 'High Shelv'];

    /** Long delay step in mm and the most the short delay takes */
    private const LONG_STEP_MM = 50;
    private const SHORT_MAX_MM = 4000;

    public function __construct(private readonly Dcx $dcx)
    {
    }

    public function dcx(): Dcx
    {
        return $this->dcx;
    }

    public function request(string $op, array $params = []): mixed
    {
        try {
            return match ($op) {
                'ping' => true,
                'status' => $this->status(),
                'state' => self::bridgeState($this->dcx->read()),
                'refresh' => ['queued' => 0, 'state' => self::bridgeState($this->dcx->read())],
                'history' => $this->history($params),
                default => throw new BridgeException(\sprintf('The DCX2496 does not take "%s".', $op), 400),
            };
        } catch (DcxException $e) {
            throw new BridgeException($e->getMessage(), DcxException::WRITE === $e->getCode() ? 502 : 409, $e);
        } catch (\InvalidArgumentException|\OutOfRangeException $e) {
            throw new BridgeException($e->getMessage(), 400, $e);
        }
    }

    /**
     * The 8x8-schema state of a DCX2496 state.
     *
     * @return array{device: array<string, mixed>, outputs: list<array<string, mixed>>, dcx: array<string, mixed>}
     */
    public static function bridgeState(DcxState $state): array
    {
        $outputs = [];
        foreach (range(1, DcxState::OUTPUTS) as $k) {
            $ch = $k + 4;
            $eqs = (int) $state->value($ch, 7);
            $peq = [];
            foreach (range(0, DcxState::EQS - 1) as $n) {
                $base = 19 + 5 * $n;
                $peq[] = [
                    'gain' => Scale::dbToPeqGain(max(-12.0, min(12.0, (float) $state->value($ch, $base + 2)))),
                    'freq' => Scale::hzToIndex((float) $state->value($ch, $base)),
                    'q' => Scale::qToIndex((float) $state->value($ch, $base + 1)),
                    'type' => (int) (array_search($state->value($ch, $base + 3), self::PEQ_TYPES, true) ?: 0),
                    'bypass' => $n >= $eqs,
                ];
            }
            $outputs[] = [
                'name' => (string) $state->value($ch, 64),
                'route' => 1 << max(0, (int) array_search($state->value($ch, 65), DcxState::INPUTS, true)),
                'hpf' => self::filter($state, $ch, 66),
                'lpf' => self::filter($state, $ch, 68),
                'peq' => $peq,
                'gain' => Scale::dbToGain(min(12.0, (float) $state->value($ch, 2))),
                'phase' => 'Inverted' === $state->value($ch, 73),
                'delay' => Scale::msToSamples($state->delayMs($ch)),
                'mute' => true === $state->value($ch, 3),
                'eq_bypass' => true !== $state->value($ch, 6),
            ];
        }

        return [
            'device' => ['model' => 'DCX2496'],
            'outputs' => $outputs,
            'dcx' => [
                'parts' => [bin2hex($state->part(0)), bin2hex($state->part(1))],
                'sha256' => $state->hash(),
                'values' => $state->toArray(),
            ],
        ];
    }

    /**
     * The DCX changes for 8x8-schema changes on $state, refusing what the DCX2496 cannot hold.
     *
     * @param array<string, mixed> $after output path ("outputs.1.gain") => 8x8 value
     *
     * @return list<array{int, int, int}>
     */
    public static function translate(DcxState $state, array $after): array
    {
        $changes = [];
        $eqNumber = [];
        foreach ($after as $path => $value) {
            if (!preg_match('/^outputs\.([0-5])\.(.+)$/', $path, $m)) {
                throw new \InvalidArgumentException(\sprintf('The DCX2496 has no setting "%s".', $path));
            }
            $ch = (int) $m[1] + 5;
            $field = $m[2];
            if (preg_match('/^peq\.([0-8])\.(gain|freq|q|type|bypass)$/', $field, $p)) {
                $base = 19 + 5 * (int) $p[1];
                match ($p[2]) {
                    'gain' => $changes[] = [$ch, $base + 2, DcxState::toRaw($ch, $base + 2, Scale::peqGainToDb(self::int($path, $value)))],
                    'freq' => $changes[] = [$ch, $base, DcxState::toRaw($ch, $base, Scale::indexToHz(self::int($path, $value)))],
                    'q' => $changes[] = [$ch, $base + 1, DcxState::toRaw($ch, $base + 1, Scale::indexToQ(self::int($path, $value)))],
                    'type' => $changes[] = [$ch, $base + 3, DcxState::toRaw($ch, $base + 3, self::PEQ_TYPES[self::int($path, $value)] ?? throw new \InvalidArgumentException(\sprintf('The DCX2496 has no PEQ type %s (%s).', $value, $path)))],
                    default => $eqNumber[$ch][(int) $p[1]] = !self::bool($path, $value),
                };
                continue;
            }
            match ($field) {
                'gain' => $changes[] = [$ch, 2, DcxState::toRaw($ch, 2, Scale::gainToDb(self::int($path, $value)))],
                'mute' => $changes[] = [$ch, 3, (int) self::bool($path, $value)],
                'phase' => $changes[] = [$ch, 73, (int) self::bool($path, $value)],
                'eq_bypass' => $changes[] = [$ch, 6, (int) !self::bool($path, $value)],
                'delay' => array_push($changes, ...self::delay($state, $ch, self::int($path, $value))),
                'hpf.freq' => $changes[] = [$ch, 67, DcxState::toRaw($ch, 67, Scale::indexToHz(self::int($path, $value)))],
                'lpf.freq' => $changes[] = [$ch, 69, DcxState::toRaw($ch, 69, Scale::indexToHz(self::int($path, $value)))],
                'hpf.slope' => $changes[] = [$ch, 66, self::slope($ch, $path, $value)],
                'lpf.slope' => $changes[] = [$ch, 68, self::slope($ch, $path, $value)],
                default => throw new \InvalidArgumentException(\sprintf('The DCX2496 backend does not set "%s".', $path)),
            };
        }
        foreach ($eqNumber as $ch => $bands) {
            $active = [];
            foreach (range(0, DcxState::EQS - 1) as $n) {
                $active[$n] = $bands[$n] ?? $n < (int) $state->value($ch, 7);
            }
            $count = \count(array_filter($active));
            if (array_slice($active, 0, $count) !== array_fill(0, $count, true)) {
                throw new \InvalidArgumentException(\sprintf('Output %d of the DCX2496 runs EQs 1..n; only its last EQs can be bypassed.', $ch - 4));
            }
            $changes[] = [$ch, 7, $count];
        }

        return $changes;
    }

    /**
     * @return array<string, mixed>
     */
    private function status(): array
    {
        $status = ['target' => 'dcx:'.$this->dcx->port()->describe(), 'id' => $this->dcx->id(), 'queued' => 0, 'resync' => null];
        try {
            return $status + ['connected' => true, 'levels' => $this->dcx->ping(), 'error' => null];
        } catch (DcxException $e) {
            return $status + ['connected' => false, 'levels' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Applies plain {path, before, after} changes, refusing all of them when any "before" differs from the device.
     *
     * @param array<string, mixed> $params
     *
     * @return array{queued: int}
     */
    private function history(array $params): array
    {
        if (isset($params['guards']) || isset($params['riders'])) {
            throw new BridgeException('The DCX2496 takes plain changes only, no guards or riders.', 400);
        }
        $state = $this->dcx->read();
        $now = self::bridgeState($state);
        $after = [];
        foreach ((array) ($params['changes'] ?? []) as $change) {
            if (!\is_array($change) || !\is_string($path = $change['path'] ?? null) || !\array_key_exists('before', $change) || !\array_key_exists('after', $change)) {
                throw new BridgeException('Invalid history field.', 400);
            }
            if (self::get($now, $path) !== $change['before']) {
                throw new BridgeException('History conflict at '.$path.'.', 409);
            }
            $after[$path] = $change['after'];
        }
        $changes = self::translate($state, $after);
        if ([] !== $changes) {
            $this->writeOrUndo($state, $changes);
        }

        return ['queued' => 0];
    }

    /**
     * Puts the native values of $paths (8x8 output paths such as "outputs.1.gain") back from $backup, verified, and
     * returns the changes written by their native path.
     *
     * @param list<string> $paths
     *
     * @return list<array{path: string, before: bool|float|string, after: bool|float|string}>
     */
    public function revert(DcxState $backup, array $paths): array
    {
        $current = $this->dcx->read();
        $changes = [];
        foreach ($paths as $path) {
            foreach (self::addresses($path) as [$ch, $param]) {
                $raw = $backup->raw($ch, $param);
                if ($raw !== $current->raw($ch, $param)) {
                    $changes[$ch.':'.$param] = [$ch, $param, $raw];
                }
            }
        }

        if ([] === $changes) {
            return [];
        }

        return array_map(static fn (array $c): array => [
            'path' => DcxState::path($c[0], $c[1]),
            'before' => $current->value($c[0], $c[1]),
            'after' => DcxState::fromRaw(...$c),
        ], $this->writeOrUndo($current, array_values($changes)));
    }

    /**
     * The native channel and parameters that translate() writes for an 8x8 output path.
     *
     * @return list<array{int, int}>
     */
    public static function addresses(string $path): array
    {
        if (!preg_match('/^outputs\.([0-5])\.(.+)$/', $path, $m)) {
            throw new \InvalidArgumentException(\sprintf('The DCX2496 has no setting "%s".', $path));
        }
        $ch = (int) $m[1] + 5;
        if (preg_match('/^peq\.([0-8])\.(gain|freq|q|type|bypass)$/', $m[2], $p)) {
            $base = 19 + 5 * (int) $p[1];

            return [[$ch, match ($p[2]) {
                'freq' => $base,
                'q' => $base + 1,
                'gain' => $base + 2,
                'type' => $base + 3,
                default => 7,
            }]];
        }
        $params = match ($m[2]) {
            'gain' => [2],
            'mute' => [3],
            'phase' => [73],
            'eq_bypass' => [6],
            'delay' => [4, 5, 75],
            'hpf.slope' => [66],
            'hpf.freq' => [67],
            'lpf.slope' => [68],
            'lpf.freq' => [69],
            default => throw new \InvalidArgumentException(\sprintf('The DCX2496 backend does not set "%s".', $path)),
        };

        return array_map(static fn (int $param): array => [$ch, $param], $params);
    }

    /**
     * Writes the changes to the state just read, puts that state back when the write fails, and returns every change
     * written.
     *
     * @param list<array{int, int, int}> $changes
     *
     * @return list<array{int, int, int}>
     */
    private function writeOrUndo(DcxState $state, array $changes): array
    {
        try {
            return $this->dcx->restore(Dcx::with($state, Dcx::mirrored($state, $changes)))['changes'];
        } catch (DcxException $e) {
            throw new DcxException($e->getMessage().' '.$this->undo($state), $e->getCode(), $e);
        }
    }

    /**
     * Puts the state before a failed write back and says how that went, for the error message.
     */
    private function undo(DcxState $before): string
    {
        try {
            $this->dcx->restore($before);

            return 'The values before the write are back.';
        } catch (DcxException $e) {
            return \sprintf('Putting the values before the write back failed too (%s); restore the per-DSP backup with sdwa5-dsp:dcx restore.', $e->getMessage());
        }
    }

    /**
     * Delay on, long delay (cm, 5 cm steps) and short delay (mm, 2 mm steps) for $samples at 48 kHz, at the speed of
     * sound the device uses for its own display.
     *
     * @return list<array{int, int, int}>
     */
    private static function delay(DcxState $state, int $ch, int $samples): array
    {
        if ($samples < 0) {
            throw new \OutOfRangeException(\sprintf('Delay must not be negative, got %d samples.', $samples));
        }
        $celsius = true === $state->value(0, 10) ? (float) $state->value(0, 11) : 20.0;
        $mm = Scale::samplesToMs($samples) * DcxState::speedOfSound($celsius);
        $longMm = $mm > self::SHORT_MAX_MM ? (int) (floor(($mm - self::SHORT_MAX_MM) / self::LONG_STEP_MM) + 1) * self::LONG_STEP_MM : 0;

        return [
            [$ch, 4, $samples > 0 ? 1 : (int) (true === $state->value($ch, 4))],
            [$ch, 5, DcxState::toRaw($ch, 5, $longMm / 10)],
            [$ch, 75, DcxState::toRaw($ch, 75, round(($mm - $longMm) / 2) * 2)],
        ];
    }

    /**
     * @return array{freq: int, slope: int}
     */
    private static function filter(DcxState $state, int $ch, int $param): array
    {
        $slope = array_search($state->value($ch, $param), self::SLOPES, true);

        return ['freq' => Scale::hzToIndex((float) $state->value($ch, $param + 1)), 'slope' => false === $slope ? 0 : (int) $slope];
    }

    private static function slope(int $ch, string $path, mixed $value): int
    {
        $filter = self::SLOPES[self::int($path, $value)] ?? throw new \InvalidArgumentException(\sprintf('The DCX2496 has no filter for slope %s (%s); it takes BW -6/-12/-18/-24/-48, BL -12/-24, LK -12/-24/-48.', $value, $path));

        return DcxState::toRaw($ch, 66, $filter);
    }

    private static function int(string $path, mixed $value): int
    {
        return \is_int($value) ? $value : throw new \InvalidArgumentException(\sprintf('%s takes an integer.', $path));
    }

    private static function bool(string $path, mixed $value): bool
    {
        return \is_bool($value) ? $value : throw new \InvalidArgumentException(\sprintf('%s takes true or false.', $path));
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function get(array $state, string $path): mixed
    {
        $node = $state;
        foreach (explode('.', $path) as $key) {
            if (!\is_array($node) || !\array_key_exists($key, $node)) {
                return null;
            }
            $node = $node[$key];
        }

        return $node;
    }
}
