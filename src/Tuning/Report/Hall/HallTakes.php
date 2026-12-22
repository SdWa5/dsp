<?php

namespace App\Tuning\Report\Hall;

use App\Measurement\Transfer;
use App\Tuning\Statistics;

/**
 * The `measure` takes of one or more directories, as every HallSection reads them, and the log rows of the
 * session's context.md that name them.
 *
 * A measure take is a JSON with a `channels` object keyed by input, each with `levels`, third-octave `bands` in
 * dBFS and, when the take had --reference, a `transfer` against the reference input. Device states (dcx-*.json,
 * 8x8-*.json) and other JSON without `channels` are skipped. A take's <name>.context.json, written by
 * `tune context`, gives the notebook's fan speeds over the take.
 */
final class HallTakes
{
    /** Mic inputs of the hall rig and their floor spots, see docs/hall-rig.html */
    public const MICS = [1 => 'F1', 2 => 'F2', 3 => 'F3'];

    /** Where the mics stood, with the title of each input there: the floor spots, the stands, or side by side */
    private const SPOTS = [
        'floor' => [1 => 'F1 (M1)', 2 => 'F2 (M2)', 3 => 'F3 (M3)'],
        'stands' => [1 => 'P1 (M1)', 2 => 'P3 (M2)', 3 => 'P2 (M3)'],
        'take 0' => [1 => 'Take 0 (M1)', 2 => 'Take 0 (M2)', 3 => 'Take 0 (M3)'],
    ];

    /** A band counts as coherent from this γ² on, the same mark measure uses for the phase */
    public const COHERENT = Transfer::PHASE_COHERENCE;

    /** @var array<string, array<string, mixed>> raw take JSON by name, in the order of their take time */
    public readonly array $takes;

    /** @var list<array{time: string, step: string, note: string}> rows of the log table in context.md */
    public readonly array $log;

    /** @var array<string, string> old take name => current name, from log rows such as "`flexy-1` → `flexy-10`" */
    public readonly array $renamed;

    /** @var array<string, array<string, array{float, float}>> take name => fan1_rpm/fan2_rpm => [min, max] */
    public readonly array $fans;

    public readonly ?HallHires $hires;

    /** The takes the fan speeds are held against: the noise floors of the hall */
    public const SILENCE = '/^silence-.+$/';

    /** Repeats of one set, <set>-r1 … -rN */
    public const REPEAT = '/^(.*)-r\d+$/';

    /**
     * @param list<string> $dirs directories with measure take JSON and an optional context.md
     *
     * @throws \InvalidArgumentException when a directory holds no measure take
     */
    public function __construct(array $dirs)
    {
        $this->hires = HallHires::find($dirs);
        $takes = $log = $renamed = $fans = [];
        foreach ($dirs as $dir) {
            $dir = rtrim($dir, '/');
            $found = 0;
            foreach (glob($dir.'/*.json') ?: [] as $path) {
                $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
                if (self::isTake($data)) {
                    $name = basename($path, '.json');
                    $takes[$name] = $data;
                    $fans[$name] = self::fanRanges($dir.'/'.$name.'.context.json');
                    ++$found;
                }
            }
            if (0 === $found) {
                throw new \InvalidArgumentException(\sprintf('No measure take JSON in %s', $dir));
            }
            if (is_file($dir.'/context.md')) {
                foreach (self::logRows((string) file_get_contents($dir.'/context.md')) as $row) {
                    $log[] = $row;
                    preg_match_all('/`([a-z0-9][a-z0-9.-]*)` → `([a-z0-9][a-z0-9.-]*)`/', $row['note'], $matches, \PREG_SET_ORDER);
                    foreach ($matches as [, $old, $new]) {
                        $renamed[$old] = $new;
                    }
                }
            }
        }
        uksort($takes, static fn (string $a, string $b): int => [(string) ($takes[$a]['time'] ?? ''), $a] <=> [(string) ($takes[$b]['time'] ?? ''), $b]);
        $this->takes = $takes;
        $this->log = $log;
        $this->renamed = $renamed;
        $this->fans = array_filter($fans);
    }

    /**
     * Whether a directory holds at least one measure take, which makes session-report draw the hall page.
     */
    public static function holds(string $dir): bool
    {
        foreach (glob(rtrim($dir, '/').'/*.json') ?: [] as $path) {
            try {
                if (self::isTake(json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR))) {
                    return true;
                }
            } catch (\JsonException) {
            }
        }

        return false;
    }

    /**
     * @return list<string> take names matching $pattern, in the order of their take time
     */
    public function named(string $pattern): array
    {
        return array_values(array_filter(array_keys($this->takes), static fn (string $n): bool => 1 === preg_match($pattern, $n)));
    }

    /**
     * The set a take belongs to: its name without -r<n>, or the name itself for a take without repeats.
     */
    public static function set(string $name): string
    {
        return 1 === preg_match(self::REPEAT, $name, $m) ? $m[1] : $name;
    }

    /**
     * The takes grouped by set, the sets and their takes in the order of their first take time.
     *
     * @param string|null $pattern regex of the set names, null for every set
     *
     * @return array<string, list<string>> set => take names
     */
    public function sets(?string $pattern = null): array
    {
        $sets = [];
        foreach (array_keys($this->takes) as $name) {
            $set = self::set($name);
            if (null === $pattern || 1 === preg_match($pattern, $set)) {
                $sets[$set][] = $name;
            }
        }

        return $sets;
    }

    /**
     * The transfer of one input over the takes of a set, per third-octave band: the mean dB, the sample standard
     * deviation (n − 1, 0 for one take) and the mean γ². Bands missing in a take are left out, so every band holds
     * all takes.
     *
     * @param list<string> $names the takes of one set
     *
     * @return list<array{hz: float, label: string, db: float, sd: float, coherence: float, n: int}>
     */
    public function setTransfer(array $names, int $input): array
    {
        $runs = [];
        foreach ($names as $name) {
            $byHz = [];
            foreach ($this->transfer($name, $input)['bands'] ?? [] as $band) {
                $byHz[(string) round((float) $band['hz'])] = $band;
            }
            $runs[] = $byHz;
        }
        $bands = [];
        foreach ($runs[0] ?? [] as $key => $first) {
            $row = array_map(static fn (array $run): ?array => $run[$key] ?? null, $runs);
            if (\in_array(null, $row, true)) {
                continue;
            }
            [$mean, $sd] = Statistics::meanAndSigma(array_map(static fn (array $b): float => (float) $b['db'], $row));
            $coherence = array_map(static fn (array $b): float => (float) ($b['coherence'] ?? 1.0), $row);
            $bands[] = [
                'hz' => (float) $first['hz'],
                'label' => (string) ($first['label'] ?? ''),
                'db' => $mean,
                'sd' => $sd,
                'coherence' => array_sum($coherence) / \count($coherence),
                'n' => \count($row),
            ];
        }

        return $bands;
    }

    /**
     * The third-octave bands of one input in dBFS, null when the take did not record it.
     *
     * @return list<array{hz: float, label: string, db: float}>|null
     */
    public function bands(string $name, int $input): ?array
    {
        return $this->takes[$name]['channels'][(string) $input]['bands'] ?? null;
    }

    /**
     * The transfer of one input against the reference input, null without one.
     *
     * @return array<string, mixed>|null
     */
    public function transfer(string $name, int $input): ?array
    {
        return $this->takes[$name]['channels'][(string) $input]['transfer'] ?? null;
    }

    /**
     * The mic calibration file `measure --cal` named for one input, as the take stores it, null without one. It
     * corrected the level bands only, never the transfer.
     */
    public function calibration(string $name, int $input): ?string
    {
        $file = $this->takes[$name]['channels'][(string) $input]['calibration'] ?? null;

        return \is_string($file) && '' !== $file ? $file : null;
    }

    /**
     * Where the mics stood in a take: "take 0" for the mic match, "stands" when the take names the calibration that
     * the match gave M2, or is the noise floor of the stands, else "floor".
     */
    public function place(string $name): string
    {
        return match (true) {
            'match' === self::set($name) => 'take 0',
            null !== $this->calibration($name, 2), str_ends_with($name, '-stands') => 'stands',
            default => 'floor',
        };
    }

    /**
     * The title of each mic input over these takes, its spot and mic such as "P3 (M2)", only the mic when they stood
     * in different places.
     *
     * @param list<string> $names
     *
     * @return array<int, string>
     */
    public function spots(array $names): array
    {
        $places = array_values(array_unique(array_map($this->place(...), $names)));

        return 1 === \count($places) ? self::SPOTS[$places[0]] : [1 => 'M1', 2 => 'M2', 3 => 'M3'];
    }

    /**
     * @return array{rms: float, peak: float, crest: float, clipped: int}|null
     */
    public function levels(string $name, int $input): ?array
    {
        return $this->takes[$name]['channels'][(string) $input]['levels'] ?? null;
    }

    /**
     * The take's trim in dB: the recording gain of the first played output that is not the reference.
     */
    public function trim(string $name): ?float
    {
        foreach ($this->takes[$name]['gains'] ?? [] as $gain) {
            return (float) $gain['to'] - (float) $gain['from'];
        }

        return null;
    }

    /**
     * Log rows that name one of the takes in backticks, by its current name or a name it had before a rename,
     * as "hh:mm: note" with the backticks dropped.
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    public function logFor(array $names): array
    {
        $tokens = $names;
        foreach ($this->renamed as $old => $new) {
            if (\in_array($new, $names, true)) {
                $tokens[] = $old;
            }
        }
        $rows = [];
        foreach ($this->log as $row) {
            foreach ($tokens as $token) {
                if (str_contains($row['note'], '`'.$token.'`')) {
                    $rows[] = $row['time'].': '.str_replace('`', '', $row['note']);
                    break;
                }
            }
        }

        return $rows;
    }

    /**
     * The take's fan speeds as "fan1 5907–6146, fan2 5890–6100 rpm", null without a thermal context.
     */
    public function fanText(string $name): ?string
    {
        if (!isset($this->fans[$name])) {
            return null;
        }
        $parts = [];
        foreach ($this->fans[$name] as $fan => [$min, $max]) {
            $parts[] = \sprintf('%s %s', substr($fan, 0, 4), $min === $max ? \sprintf('%.0f', $min) : \sprintf('%.0f–%.0f', $min, $max));
        }

        return implode(', ', $parts).' rpm';
    }

    /**
     * The fastest fan of any silence take, null when no silence take has a thermal context.
     */
    public function quietFans(): ?float
    {
        $max = null;
        foreach ($this->named(self::SILENCE) as $name) {
            foreach ($this->fans[$name] ?? [] as [, $fastest]) {
                $max = max($max ?? $fastest, $fastest);
            }
        }

        return $max;
    }

    /**
     * The takes among $names whose fans ran faster than in any silence take.
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    public function loud(array $names): array
    {
        $quiet = $this->quietFans();
        if (null === $quiet) {
            return [];
        }

        return array_values(array_filter($names, fn (string $n): bool => [] !== array_filter($this->fans[$n] ?? [], static fn (array $r): bool => $r[1] > $quiet)));
    }

    /**
     * Min and max of fan1_rpm and fan2_rpm over the thermal samples of a context file, [] without one.
     *
     * @return array<string, array{float, float}>
     */
    private static function fanRanges(string $path): array
    {
        $context = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $ranges = [];
        foreach (\is_array($context) && \is_array($context['thermal'] ?? null) ? $context['thermal'] : [] as $sample) {
            foreach (['fan1_rpm', 'fan2_rpm'] as $fan) {
                if (\is_array($sample) && is_numeric($sample[$fan] ?? null)) {
                    $rpm = (float) $sample[$fan];
                    $ranges[$fan] = [min($ranges[$fan][0] ?? $rpm, $rpm), max($ranges[$fan][1] ?? $rpm, $rpm)];
                }
            }
        }
        ksort($ranges);

        return $ranges;
    }

    /**
     * @param mixed $data decoded JSON
     */
    private static function isTake(mixed $data): bool
    {
        return \is_array($data) && isset($data['channels']) && \is_array($data['channels']) && !isset($data['shots']);
    }

    /**
     * The rows "| hh:mm | step | note |" of the log table.
     *
     * @return list<array{time: string, step: string, note: string}>
     */
    private static function logRows(string $markdown): array
    {
        $rows = [];
        foreach (explode("\n", $markdown) as $line) {
            if (preg_match('/^\|\s*(\d{1,2}:\d{2})\s*\|\s*([^|]*?)\s*\|\s*(.*?)\s*\|\s*$/u', $line, $m)) {
                $rows[] = ['time' => $m[1], 'step' => $m[2], 'note' => $m[3]];
            }
        }

        return $rows;
    }
}
