<?php

namespace App\Tuning;

use App\Measurement\Levels;
use App\Measurement\Polarity;
use App\Measurement\Response;
use App\Measurement\Transfer;

/**
 * The shots of one take with their transfer functions on one time base, see Rig.
 *
 * A take with several mics keeps the first mic in $transfers, $levels and $snr, so every reader of a one-mic take
 * works on it unchanged, and the further mics in $mics with their inputs in $inputs. A take without the further
 * mics, also one written before they existed, is a one-mic take. $calibrations hold the mic calibration of each mic
 * that has one; Mics subtracts them from the magnitudes and bands, while the transfers stay as recorded for align and
 * phase.
 */
final readonly class TakeSet
{
    /**
     * @param non-empty-list<Shot>                                                                                       $shots
     * @param non-empty-list<Transfer>                                                                                   $transfers    one per shot
     * @param non-empty-list<Levels>                                                                                     $levels       the recorded mic channel per shot
     * @param list<string>                                                                                               $warnings
     * @param array<string, string>                                                                                      $files        recording, playback and JSON paths
     * @param list<array{hz: float, db: float}>|null                                                                     $noise        octave levels of the silent lead, see Snr; null for takes without
     * @param list<list<array{hz: float, db: float}>>                                                                    $snr          per shot, signal minus noise per octave; empty without noise
     * @param list<int>                                                                                                  $inputs       the mic inputs of the interface, first mic first; empty for one mic
     * @param list<array{transfers: list<Transfer>, levels: list<Levels>, snr: list<list<array{hz: float, db: float}>>}> $mics
     *                                                                                                                                 the further mics from the second, each with one transfer and level per shot
     * @param array<int, Response>                                                                                       $calibrations
     *                                                                                                                                 mic index (0 the first mic) => its calibration curve
     */
    public function __construct(
        public array $shots,
        public array $transfers,
        public array $levels,
        public array $warnings = [],
        public array $files = [],
        public ?array $noise = null,
        public array $snr = [],
        public array $inputs = [],
        public array $mics = [],
        public array $calibrations = [],
    ) {
        if ([] !== $mics && \count($inputs) !== \count($mics) + 1) {
            throw new \InvalidArgumentException('A take with several mics names the input of every mic.');
        }
        foreach ($mics as $mic) {
            if (\count($mic['transfers']) !== \count($shots) || \count($mic['levels']) !== \count($shots)) {
                throw new \InvalidArgumentException('Every mic of a take has one transfer and one level per shot.');
            }
        }
        foreach (array_keys($calibrations) as $m) {
            if ($m < 0 || $m >= 1 + \count($mics)) {
                throw new \InvalidArgumentException(\sprintf('The take has no mic %d to calibrate.', $m + 1));
            }
        }
    }

    /**
     * How many mics recorded every shot, 1 without further mics.
     */
    public function micCount(): int
    {
        return 1 + \count($this->mics);
    }

    /**
     * The take as mic $m alone recorded it, 0 the first mic: its transfers, levels and SNR on the same shots.
     */
    public function forMic(int $m): self
    {
        if (0 === $m) {
            return $this;
        }
        $mic = $this->mics[$m - 1] ?? throw new \OutOfRangeException(\sprintf('The take has no mic %d.', $m + 1));
        // The constructor holds one per shot, and a take has a shot at least
        if ([] === $mic['transfers'] || [] === $mic['levels']) {
            throw new \LogicException('A mic of the take has no shot.');
        }

        return new self($this->shots, $mic['transfers'], $mic['levels'], $this->warnings, $this->files, $this->noise, $mic['snr'], calibrations: isset($this->calibrations[$m]) ? [$this->calibrations[$m]] : []);
    }

    /**
     * The input of mic $m for messages, such as "input 2"; "mic 1" when the take names no inputs.
     */
    public function micLabel(int $m): string
    {
        return isset($this->inputs[$m]) ? \sprintf('input %d', $this->inputs[$m]) : \sprintf('mic %d', $m + 1);
    }

    /**
     * Delay of shot $k minus that of shot $base in ms, null when one of them has no clear peak.
     */
    public function relativeDelayMs(int $k, int $base = 0): ?float
    {
        $a = $this->transfers[$k]->delayMs();
        $b = $this->transfers[$base]->delayMs();

        return null === $a || null === $b ? null : $a - $b;
    }

    /**
     * A take read back from its JSON (see toArray()). The transfers hold the thinned points instead of every bin,
     * which ComplexResponse and Check take as they are. A further mic's record must name the input mic_inputs lists
     * for its place, so a reordered shot cannot swap two mics.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $shots = $transfers = $levels = $snr = [];
        $octaves = static fn (mixed $list): array => array_map(
            static fn (array $o): array => ['hz' => (float) $o['hz'], 'db' => (float) $o['db']],
            array_values(array_filter((array) $list, 'is_array')),
        );
        $inputs = array_values(array_filter((array) ($data['mic_inputs'] ?? []), 'is_int'));
        $mics = array_fill(0, max(0, \count($inputs) - 1), ['transfers' => [], 'levels' => [], 'snr' => []]);
        foreach ((array) ($data['shots'] ?? []) as $shot) {
            if (!\is_array($shot)) {
                throw new \InvalidArgumentException('A shot of the take misses its transfer, points or levels.');
            }
            $outputs = array_values(array_filter((array) ($shot['outputs'] ?? []), 'is_int'));
            if ([] === $outputs) {
                throw new \InvalidArgumentException('A shot of the take names no output.');
            }
            $shots[] = new Shot((string) ($shot['label'] ?? ''), $outputs);
            [$transfers[], $levels[], $own] = self::micFromArray($shot, (int) ($data['rate'] ?? 48000), $octaves);
            if (null !== $own) {
                $snr[] = $own;
            }
            foreach ($mics as $m => $mic) {
                $further = $shot['mics'][$m] ?? null;
                if (!\is_array($further)) {
                    throw new \InvalidArgumentException(\sprintf('A shot of the take misses mic %d.', $m + 2));
                }
                if (($further['input'] ?? $inputs[$m + 1]) !== $inputs[$m + 1]) {
                    throw new \InvalidArgumentException(\sprintf('A shot of the take holds input %s where mic %d on input %d belongs.', json_encode($further['input']), $m + 2, $inputs[$m + 1]));
                }
                [$mics[$m]['transfers'][], $mics[$m]['levels'][], $own] = self::micFromArray($further, (int) ($data['rate'] ?? 48000), $octaves);
                if (null !== $own) {
                    $mics[$m]['snr'][] = $own;
                }
            }
        }
        if ([] === $shots) {
            throw new \InvalidArgumentException('The take holds no shot.');
        }
        foreach ($mics as $m => $mic) {
            $mics[$m]['snr'] = \count($mic['snr']) === \count($shots) ? $mic['snr'] : [];
        }

        return new self(
            $shots,
            $transfers,
            $levels,
            array_values(array_map(strval(...), (array) ($data['warnings'] ?? []))),
            array_filter((array) ($data['files'] ?? []), 'is_string'),
            \is_array($data['noise'] ?? null) ? $octaves($data['noise']) : null,
            \count($snr) === \count($shots) ? $snr : [],
            [] === $mics ? [] : $inputs,
            $mics,
            self::calibrationsFromArray($data['calibrations'] ?? null, \count($mics) + 1),
        );
    }

    /**
     * The calibration curves of a take read back, mic index => curve; curves of mics the take lacks are skipped.
     *
     * @return array<int, Response>
     */
    private static function calibrationsFromArray(mixed $data, int $micCount): array
    {
        $calibrations = [];
        foreach (\is_array($data) ? $data : [] as $m => $curve) {
            if (!is_numeric($m) || (int) $m < 0 || (int) $m >= $micCount || !\is_array($curve) || !\is_array($curve['freqs'] ?? null) || !\is_array($curve['db'] ?? null)) {
                continue;
            }
            $calibrations[(int) $m] = new Response(
                array_values(array_map(floatval(...), $curve['freqs'])),
                array_values(array_map(floatval(...), $curve['db'])),
            );
        }

        return $calibrations;
    }

    /**
     * One mic of a shot read back: its transfer, levels and SNR, if any.
     *
     * @param array<mixed>                                       $shot    with transfer, points and levels
     * @param \Closure(mixed): list<array{hz: float, db: float}> $octaves
     *
     * @return array{Transfer, Levels, list<array{hz: float, db: float}>|null}
     */
    private static function micFromArray(array $shot, int $rate, \Closure $octaves): array
    {
        if (!\is_array($shot['transfer'] ?? null) || !\is_array($shot['points'] ?? null) || !\is_array($shot['levels'] ?? null)) {
            throw new \InvalidArgumentException('A shot of the take misses its transfer, points or levels.');
        }
        $t = $shot['transfer'];
        $points = array_values(array_filter($shot['points'], 'is_array'));
        $l = $shot['levels'];

        return [
            new Transfer(
                $rate,
                (int) ($t['lag'] ?? 0),
                isset($t['delay']) ? (float) $t['delay'] : null,
                (float) ($t['aligned'] ?? 0.0),
                Polarity::tryFrom((string) ($t['polarity'] ?? '')) ?? Polarity::Unclear,
                isset($t['peak_phase']) ? (float) $t['peak_phase'] : null,
                (float) ($t['peak_ratio'] ?? 0.0),
                (int) ($t['segments'] ?? 0),
                array_map(static fn (array $p): float => (float) $p[0], $points),
                array_map(static fn (array $p): float => (float) $p[1], $points),
                array_map(static fn (array $p): float => (float) $p[2], $points),
                array_map(static fn (array $p): float => (float) $p[3], $points),
                array_map(static fn (array $b): array => [
                    'hz' => (float) $b['hz'],
                    'label' => (string) $b['label'],
                    'db' => (float) $b['db'],
                    'phase' => isset($b['phase']) ? (float) $b['phase'] : null,
                    'coherence' => (float) $b['coherence'],
                ], array_values(array_filter((array) ($t['bands'] ?? []), 'is_array'))),
                array_values(array_map(strval(...), (array) ($t['warnings'] ?? []))),
                isset($t['onset']) ? (int) $t['onset'] : null,
            ),
            new Levels((float) ($l['rms'] ?? Levels::FLOOR), (float) ($l['peak'] ?? Levels::FLOOR), (int) ($l['clipped'] ?? 0), (int) ($l['samples'] ?? 0)),
            \is_array($shot['snr'] ?? null) ? $octaves($shot['snr']) : null,
        ];
    }

    /**
     * @param string $path a take's JSON file
     */
    public static function read(string $path): self
    {
        $data = json_decode((string) @file_get_contents($path), true);
        if (!\is_array($data)) {
            throw new \InvalidArgumentException(\sprintf('%s is no take.', $path));
        }

        return self::fromArray($data);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $shots = [];
        foreach ($this->shots as $k => $shot) {
            $shots[] = [
                'label' => $shot->label,
                'outputs' => $shot->outputs,
                'levels' => $this->levels[$k]->toArray(),
                'relative_delay_ms' => null === ($ms = $this->relativeDelayMs($k)) ? null : round($ms, 4),
                'transfer' => $this->transfers[$k]->toArray(),
                'points' => $this->transfers[$k]->points(),
            ] + (isset($this->snr[$k]) ? ['snr' => $this->snr[$k]] : []) + ([] === $this->mics ? [] : ['mics' => array_map(
                static fn (int $input, array $mic): array => [
                    'input' => $input,
                    'levels' => $mic['levels'][$k]->toArray(),
                    'transfer' => $mic['transfers'][$k]->toArray(),
                    'points' => $mic['transfers'][$k]->points(),
                ] + (isset($mic['snr'][$k]) ? ['snr' => $mic['snr'][$k]] : []),
                \array_slice($this->inputs, 1),
                $this->mics,
            )]);
        }

        return ['rate' => $this->transfers[0]->rate, 'shots' => $shots, 'warnings' => $this->warnings, 'files' => $this->files]
            + (null === $this->noise ? [] : ['noise' => $this->noise])
            + ([] === $this->mics ? [] : ['mic_inputs' => $this->inputs])
            + ([] === $this->calibrations ? [] : ['calibrations' => (object) array_map(
                static fn (Response $curve): array => ['freqs' => $curve->freqs, 'db' => $curve->db],
                $this->calibrations,
            )]);
    }
}
