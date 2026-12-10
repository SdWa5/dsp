<?php

namespace App\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Bridge\HistoryPatch;
use App\Client\Matrix;
use App\Measurement\Levels;
use App\Measurement\Playback;
use App\Measurement\Polarity;
use App\Measurement\Transfer;
use App\Protocol\Channel;

/**
 * Bench verification B0 to B6 of the device rig on loopbacks: output A and output B each play into an input of
 * the interface, a third output into the reference input. Each check is measured against a numeric limit, the
 * first failing check stops the run, and the device is put back whatever happens.
 *
 * B0 reads the raw configuration. B1 checks both loopbacks flat, coherent, normal and without a delay between
 * them. B2 plants an inversion and a delay of PLANT_DELAY samples on B and finds both. B3 makes A and B the two
 * ways of a 1 kHz LR-24 crossover, has align find the plant and apply the fix, and sums both ways around the
 * crossing. B4 reverts and compares the configuration with B0. B5 crashes a take and recovers it. B6 runs the
 * filter shapes.
 *
 * Three things the hand commands of the bench missed, which the runner covers:
 * - dump opens hidraw while the bridge holds it, so the configuration comes from the bridge's config op;
 * - Tuning::revert() puts back only what apply() wrote, so the runner notes the start value of every path it
 *   plants and writes them back itself;
 * - verify measures the sum shot on the input of its first output only, so the runner sums both solos numerically.
 */
final class Bench
{
    /** Largest third-octave deviation from the mean of a loopback, 100 Hz to 10 kHz, in dB */
    public const FLAT_DB = 0.2;
    public const FLAT_FROM = 100.0;
    public const FLAT_TO = 10000.0;
    /** Smallest mean γ² of a loopback from FLAT_FROM to FLAT_TO */
    public const COHERENCE = 0.98;
    /** Largest error of a measured delay, in samples */
    public const DELAY_SAMPLES = 0.1;
    /** Delay planted on B, in samples (0.25 ms at 48 kHz) */
    public const PLANT_DELAY = 12;
    /** Crossover of B3: frequency index 170 (1000 Hz) and slope 10 (LK -24) */
    public const CROSSOVER_INDEX = 170;
    public const CROSSOVER_SLOPE = 10;
    /** Window of the summed ways around the crossing and its largest deviation from its mean, in dB */
    public const SUM_FROM = 500.0;
    public const SUM_TO = 2000.0;
    public const SUM_DB = 0.2;

    /** @var list<array{check: string, pass: bool|null, measured: string, limit: string}> */
    private array $rows = [];
    /** @var list<string> */
    private array $warnings = [];
    /** @var array<string, mixed> path => value before the bench planted it */
    private array $ledger = [];
    private ?string $before = null;

    /**
     * @param array<string, mixed>            $rig      a device rig for RigFactory::create()
     * @param int                             $a        channel index of output A, group a
     * @param int                             $b        channel index of output B, group b, which gets the plants
     * @param \Closure(string, string): void  $crash    gets the socket and the directory and must leave a crashed take
     * @param (\Closure(string): string)|null $shapes   gets the directory and returns the path of the sdwa5-dsp:filter-shapes JSON; null skips B6
     * @param (\Closure(string): void)|null   $progress
     */
    public function __construct(
        private readonly BridgeClient $bridge,
        private readonly Tuning $tuning,
        private readonly string $directory,
        private readonly array $rig,
        private readonly int $a,
        private readonly int $b,
        private readonly \Closure $crash,
        private readonly ?\Closure $shapes,
        private readonly ?\Closure $progress = null,
    ) {
    }

    /**
     * Runs the checks up to the first failure and puts the device back. Throws before anything is written when the
     * device is not connected or a measurement left a restore file.
     *
     * @return array{rows: list<array{check: string, pass: bool|null, measured: string, limit: string}>, warnings: list<string>}
     */
    public function run(): array
    {
        $status = $this->bridge->request('status');
        if (!\is_array($status) || true !== ($status['connected'] ?? null)) {
            throw new BridgeException('The device is not connected.', 409);
        }
        if (is_file(Playback::restoreFile($this->bridge->socketPath()))) {
            throw new BridgeException('A measurement did not put the device back. Run bin/console sdwa5-dsp:measure --restore first.', 409);
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $this->directory));
        }
        $this->rows = $this->warnings = $this->ledger = [];
        $this->before = null;
        $steps = ['B0' => $this->b0(...), 'B1' => $this->b1(...), 'B2' => $this->b2(...), 'B3' => $this->b3(...), 'B4' => $this->b4(...), 'B5' => $this->b5(...), 'B6' => $this->b6(...)];
        try {
            foreach ($steps as $check => $step) {
                $this->say(\sprintf('%s…', $check));
                try {
                    $step();
                } catch (\Throwable $e) {
                    $this->row($check, false, $e->getMessage(), '–');
                }
                if (!self::passed($this->rows)) {
                    break;
                }
            }
        } finally {
            $this->cleanup();
        }

        return ['rows' => $this->rows, 'warnings' => $this->warnings];
    }

    /**
     * True when no row failed; skipped rows (null) pass.
     *
     * @param list<array{check: string, pass: bool|null, measured: string, limit: string}> $rows
     */
    public static function passed(array $rows): bool
    {
        return [] === array_filter($rows, static fn (array $row): bool => false === $row['pass']);
    }

    /**
     * The report as Markdown: $header, the table and, after a failure, the check it stopped at, then the warnings.
     *
     * @param list<array{check: string, pass: bool|null, measured: string, limit: string}> $rows
     * @param list<string>                                                                 $warnings
     */
    public static function markdown(array $rows, string $header, array $warnings = []): string
    {
        $lines = [$header, '', '| Check | Result | Measured | Limit |', '|---|---|---|---|'];
        foreach ($rows as $row) {
            $lines[] = \sprintf('| %s | %s | %s | %s |', $row['check'], match ($row['pass']) {
                true => '✅',
                false => '❌',
                null => '–',
            }, str_replace('|', '\|', $row['measured']), $row['limit']);
        }
        foreach ($rows as $row) {
            if (false === $row['pass']) {
                $lines[] = '';
                $lines[] = \sprintf('Stopped at %s.', $row['check']);
                break;
            }
        }
        if ([] !== $warnings) {
            $lines[] = '';
            foreach ($warnings as $warning) {
                $lines[] = '- '.$warning;
            }
        }

        return implode("\n", $lines)."\n";
    }

    private function b0(): void
    {
        $this->before = $this->config();
        file_put_contents($this->directory.'/before.bin', $this->before);
        $this->row('B0 raw config', true, \sprintf('%d bytes', \strlen($this->before)), 'read through the bridge');
    }

    private function b1(): void
    {
        $after = [];
        foreach ([$this->a, $this->b] as $ch) {
            $i = $ch - 8;
            $after += ["outputs.$i.phase" => false, "outputs.$i.delay" => 0, "outputs.$i.eq_bypass" => true, "outputs.$i.hpf.slope" => 0, "outputs.$i.lpf.slope" => 0, "outputs.$i.comp.ratio" => 0];
            if (0 === $this->state()['outputs'][$i]['route']) {
                $after["outputs.$i.route"] = 1;
            }
        }
        $this->plant($after);
        $this->tuning->start($this->rig, ['a' => [$this->a], 'b' => [$this->b]]);
        $set = $this->tuning->check(progress: $this->progress)['set'];
        foreach ($set->transfers as $k => $t) {
            $flat = self::flatness($t);
            $coherence = $t->meanCoherence(self::FLAT_FROM, self::FLAT_TO);
            $this->row(
                'B1 '.$set->shots[$k]->label,
                Polarity::Normal === $t->polarity && null !== $flat && $flat <= self::FLAT_DB && $coherence >= self::COHERENCE,
                \sprintf('%s, %s, γ² %.3f', $t->polarity->value, null === $flat ? 'no bands' : \sprintf('±%.2f dB', $flat), $coherence),
                \sprintf('normal, ±%.1f dB 100 Hz to 10 kHz, γ² ≥ %.2f', self::FLAT_DB, self::COHERENCE),
            );
        }
        $this->delayRow('B1 delay', $set, 0.0);
    }

    private function b2(): void
    {
        $i = $this->b - 8;
        $this->plant(["outputs.$i.phase" => true, "outputs.$i.delay" => self::PLANT_DELAY]);
        $this->bridge->request('refresh');
        Settle::wait($this->bridge, 60.0);
        $output = $this->state()['outputs'][$i];
        $this->row('B2 plant', true === $output['phase'] && self::PLANT_DELAY === $output['delay'], \sprintf('phase %s, delay %d', json_encode($output['phase']), $output['delay']), \sprintf('phase true, delay %d, read back', self::PLANT_DELAY));
        $rows = $this->tuning->check(progress: $this->progress);
        [$flagsA, $flagsB] = [$rows['rows'][0]['flags'], $rows['rows'][1]['flags']];
        $this->row('B2 polarity', \in_array('inverted', $flagsB, true) && !\in_array('inverted', $flagsA, true), \sprintf('%s %s, %s %s', Channel::label($this->a), $rows['set']->transfers[0]->polarity->value, Channel::label($this->b), $rows['set']->transfers[1]->polarity->value), \sprintf('only %s inverted', Channel::label($this->b)));
        $this->delayRow('B2 delay', $rows['set'], self::PLANT_DELAY);
    }

    private function b3(): void
    {
        [$ia, $ib] = [$this->a - 8, $this->b - 8];
        $this->plant(["outputs.$ia.lpf.freq" => self::CROSSOVER_INDEX, "outputs.$ia.lpf.slope" => self::CROSSOVER_SLOPE, "outputs.$ib.hpf.freq" => self::CROSSOVER_INDEX, "outputs.$ib.hpf.slope" => self::CROSSOVER_SLOPE]);
        $proposal = $this->tuning->align('a', 'b', $this->progress);
        $delay = (float) $proposal['delay'];
        $this->row('B3 align', true === $proposal['invert'] && abs($delay + self::PLANT_DELAY) <= self::DELAY_SAMPLES, \sprintf('invert %s, delay %+.2f samples', json_encode($proposal['invert']), $delay), \sprintf('invert, %+d ± %.1f samples', -self::PLANT_DELAY, self::DELAY_SAMPLES));
        if (!self::passed($this->rows)) {
            return;
        }
        $expected = ["outputs.$ib.delay" => 0, "outputs.$ib.phase" => false];
        $changes = [];
        foreach ((array) $proposal['changes'] as $change) {
            $changes[(string) $change['path']] = $change['after'];
        }
        ksort($changes);
        ksort($expected);
        $this->row('B3 changes', $changes === $expected, (string) json_encode($changes), (string) json_encode($expected));
        if (!self::passed($this->rows)) {
            return;
        }
        $applied = $this->tuning->apply('align');
        ksort($applied);
        $this->row('B3 apply', $applied === $expected, (string) json_encode($applied), 'read back as proposed');
        if (!self::passed($this->rows)) {
            return;
        }
        $set = $this->tuning->check(progress: $this->progress)['set'];
        $sum = ComplexResponse::fromTransfer($set->transfers[0])->plus(ComplexResponse::fromTransfer($set->transfers[1]));
        $db = [];
        foreach ($sum->db() as $k => $value) {
            if ($sum->freqs[$k] >= self::SUM_FROM && $sum->freqs[$k] <= self::SUM_TO) {
                $db[] = $value;
            }
        }
        $deviation = [] === $db ? null : self::deviation($db);
        $this->row('B3 sum', null !== $deviation && $deviation <= self::SUM_DB, null === $deviation ? 'no points' : \sprintf('±%.2f dB', $deviation), \sprintf('±%.1f dB 500 Hz to 2 kHz', self::SUM_DB));
    }

    private function b4(): void
    {
        $this->tuning->revert();
        $this->writeBack();
        $after = $this->config();
        file_put_contents($this->directory.'/after.bin', $after);
        $this->compareRow('B4 config back', $after);
    }

    private function b5(): void
    {
        $file = Playback::restoreFile($this->bridge->socketPath());
        ($this->crash)($this->bridge->socketPath(), $this->directory);
        $this->row('B5 crash', is_file($file), is_file($file) ? 'restore file left' : 'no restore file', 'take killed, restore file left');
        if (!self::passed($this->rows)) {
            return;
        }
        $replayed = (new Playback($this->bridge))->recover();
        $this->row('B5 recover', null !== $replayed, null === $replayed ? 'nothing replayed' : \sprintf('%d frames replayed', \count($replayed['frames'])), 'restore file replayed');
        if (!self::passed($this->rows)) {
            return;
        }
        $this->compareRow('B5 config back', $this->config());
    }

    private function b6(): void
    {
        if (null === $this->shapes) {
            $this->row('B6 filter shapes', null, 'skipped', '–');

            return;
        }
        $path = ($this->shapes)($this->directory);
        $data = json_decode((string) @file_get_contents($path), true);
        $cases = \is_array($data) && \is_array($data['cases'] ?? null) ? $data['cases'] : [];
        $fit = \count(array_filter($cases, static fn (mixed $case): bool => \is_array($case) && true === ($case['fit']['fits'] ?? null)));
        $this->row('B6 filter shapes', [] !== $cases && $fit === \count($cases), \sprintf('%d of %d fit', $fit, \count($cases)), 'every case fits');
    }

    /**
     * Each part on its own, so that a failing one leaves the others to run; their errors become warnings.
     */
    private function cleanup(): void
    {
        $parts = [
            'Recover' => fn () => (new Playback($this->bridge))->recover(),
            'Revert' => fn () => null === $this->tuning->session() ? null : $this->tuning->revert(),
            'Write back' => $this->writeBack(...),
            'Discard' => fn () => $this->tuning->discard(),
        ];
        foreach ($parts as $part => $work) {
            try {
                $work();
            } catch (\Throwable $e) {
                $this->warnings[] = \sprintf('%s failed: %s', $part, $e->getMessage());
            }
        }
        if (self::passed($this->rows) || null === $this->before) {
            return;
        }
        try {
            $differs = self::differences($this->before, $this->config());
            if ([] !== $differs) {
                $this->warnings[] = \sprintf('The device differs from B0 in %d bytes. Load %s/backup-*.json in the editor.', \count($differs), $this->directory);
            }
        } catch (\Throwable $e) {
            $this->warnings[] = 'Final compare failed: '.$e->getMessage();
        }
    }

    /**
     * Writes $after and notes each path's value before its first plant.
     *
     * @param array<string, mixed> $after
     */
    private function plant(array $after): void
    {
        Settle::wait($this->bridge);
        $state = $this->state();
        foreach (array_keys($after) as $path) {
            if (!\array_key_exists($path, $this->ledger)) {
                $this->ledger[$path] = HistoryPatch::get($state, $path);
            }
        }
        $this->history($state, $after);
    }

    /**
     * Puts every planted path back to its value before the bench.
     */
    private function writeBack(): void
    {
        if ([] === $this->ledger) {
            return;
        }
        Settle::wait($this->bridge);
        $this->history($this->state(), $this->ledger);
        $this->ledger = [];
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $after
     */
    private function history(array $state, array $after): void
    {
        $changes = HistoryPatch::changes($state, $after);
        if ([] !== $changes) {
            $this->bridge->request('history', ['changes' => $changes]);
            Settle::wait($this->bridge);
        }
    }

    /**
     * The raw configuration as the device has it: read again, then fetched from the bridge.
     */
    private function config(): string
    {
        Settle::wait($this->bridge);
        $this->bridge->request('refresh');
        Settle::wait($this->bridge, 60.0);
        $hex = $this->bridge->request('config');
        $bytes = \is_string($hex) ? @hex2bin($hex) : false;
        if (false === $bytes || '' === $bytes) {
            throw new \RuntimeException('The bridge sent no configuration.');
        }

        return $bytes;
    }

    private function compareRow(string $check, string $after): void
    {
        \assert(null !== $this->before);
        $differs = self::differences($this->before, $after);
        $this->row($check, [] === $differs, [] === $differs ? 'equal' : \sprintf('%d bytes differ, first at %s', \count($differs), implode(', ', \array_slice($differs, 0, 5))), 'equal to B0');
    }

    /**
     * Positions of the differing bytes as page:offset.
     *
     * @return list<string>
     */
    private static function differences(string $before, string $after): array
    {
        $differs = [];
        for ($i = 0, $n = max(\strlen($before), \strlen($after)); $i < $n; ++$i) {
            if (($before[$i] ?? null) !== ($after[$i] ?? null)) {
                $differs[] = \sprintf('%d:%d', intdiv($i, Matrix::CONFIG_PAGE_SIZE), $i % Matrix::CONFIG_PAGE_SIZE);
            }
        }

        return $differs;
    }

    /**
     * A row for B's delay against A's in samples, $expected ± DELAY_SAMPLES.
     */
    private function delayRow(string $check, TakeSet $set, float $expected): void
    {
        $ms = $set->relativeDelayMs(1);
        $samples = null === $ms ? null : $ms * $set->transfers[1]->rate / 1000;
        $this->row($check, null !== $samples && abs($samples - $expected) <= self::DELAY_SAMPLES, null === $samples ? 'no clear peak' : \sprintf('%+.2f samples', $samples), \sprintf('%+.0f ± %.1f samples', $expected, self::DELAY_SAMPLES));
    }

    /**
     * Largest deviation of a third-octave band from FLAT_FROM to FLAT_TO from their mean, null without bands.
     */
    private static function flatness(Transfer $t): ?float
    {
        $db = [];
        foreach ($t->bands as $band) {
            if ($band['hz'] >= self::FLAT_FROM && $band['hz'] <= self::FLAT_TO && $band['db'] > Levels::FLOOR) {
                $db[] = $band['db'];
            }
        }

        return [] === $db ? null : self::deviation($db);
    }

    /**
     * @param non-empty-list<float> $values
     */
    private static function deviation(array $values): float
    {
        $mean = array_sum($values) / \count($values);

        return max(array_map(static fn (float $v): float => abs($v - $mean), $values));
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $state = $this->bridge->request('state');
        if (!\is_array($state) || !\is_array($state['outputs'] ?? null)) {
            throw new BridgeException('The bridge sent no device state.', 409);
        }

        return $state;
    }

    private function row(string $check, ?bool $pass, string $measured, string $limit): void
    {
        $this->rows[] = ['check' => $check, 'pass' => $pass, 'measured' => $measured, 'limit' => $limit];
    }

    private function say(string $line): void
    {
        if (null !== $this->progress) {
            ($this->progress)($line);
        }
    }
}
