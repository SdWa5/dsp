<?php

namespace App\Tuning;

use App\Tuning\Report\SpeakerComparisonSection;

/**
 * The takes of a speaker comparison run: every mic, every signal, every repeat, named
 * cmp-<mic>[-<signal>]-<n> as SpeakerComparisonSection reads them. Numbers continue after the highest existing take
 * of a prefix, so a rerun never overwrites a take.
 */
final class ComparisonRun
{
    private const NAME = '/^[a-z0-9]+$/';
    private const RIG_KEYS = ['level', 'period', 'seed'];

    /**
     * "headset" or "headset:Headset Mic", the name and the ALSA capture source to select for it.
     *
     * @return array{name: string, source: ?string}
     */
    public static function mic(string $value): array
    {
        $parts = explode(':', $value, 2);
        if (!preg_match(self::NAME, $parts[0]) || (isset($parts[1]) && '' === trim($parts[1]))) {
            throw new \InvalidArgumentException(\sprintf('--mic takes <name>[:<capture source>] with a name of a-z and 0-9, e.g. headset:Front Mic, got "%s".', $value));
        }

        return ['name' => $parts[0], 'source' => isset($parts[1]) ? trim($parts[1]) : null];
    }

    /**
     * "quiet:level=-30,seed=7", a name and laptop rig values that replace the options for its takes.
     *
     * @return array{name: string, rig: array<string, int|float>}
     */
    public static function signal(string $value): array
    {
        $parts = explode(':', $value, 2);
        if (!preg_match(self::NAME, $parts[0]) || !isset($parts[1])) {
            throw new \InvalidArgumentException(\sprintf('--signal takes <name>:<key>=<value>,… with a name of a-z and 0-9, got "%s".', $value));
        }
        $rig = [];
        foreach (explode(',', $parts[1]) as $pair) {
            [$key, $number] = array_map(trim(...), explode('=', $pair, 2)) + [1 => ''];
            $valid = match ($key) {
                'level' => is_numeric($number),
                'period', 'seed' => 1 === preg_match('/^[1-9]\d*$/', $number),
                default => false,
            };
            if (!$valid) {
                throw new \InvalidArgumentException(\sprintf('--signal takes the keys %s with a number (period and seed whole from 1), got "%s".', implode(', ', self::RIG_KEYS), $pair));
            }
            $rig[$key] = 'level' === $key ? (float) $number : (int) $number;
        }

        return ['name' => $parts[0], 'rig' => $rig];
    }

    /**
     * The takes in order mic, signal, repeat, so the capture source switches once per mic. Without signals each mic
     * gets one set of takes on the rig of the options.
     *
     * @param list<array{name: string, source: ?string}>               $mics
     * @param list<array{name: string, rig: array<string, int|float>}> $signals
     * @param list<string>                                             $existing take names already in the directory
     *
     * @return list<array{name: string, mic: string, source: ?string, rig: array<string, int|float>}>
     */
    public static function plan(array $mics, array $signals, int $repeats, array $existing): array
    {
        if ([] === $mics) {
            throw new \InvalidArgumentException('Name at least one --mic.');
        }
        if ($repeats < 1) {
            throw new \InvalidArgumentException('--repeats must be a whole number from 1.');
        }
        foreach (['--mic' => $mics, '--signal' => $signals] as $option => $list) {
            $names = array_column($list, 'name');
            if (\count($names) !== \count(array_unique($names))) {
                throw new \InvalidArgumentException(\sprintf('%s names must differ.', $option));
            }
        }
        $steps = [];
        foreach ($mics as $mic) {
            foreach ([] === $signals ? [null] : $signals as $signal) {
                $prefix = 'cmp-'.$mic['name'].(null === $signal ? '' : '-'.$signal['name']);
                $n = self::highest($prefix, $existing);
                for ($k = 0; $k < $repeats; ++$k) {
                    $name = $prefix.'-'.++$n;
                    \assert(1 === preg_match(SpeakerComparisonSection::TAKES, $name));
                    $steps[] = ['name' => $name, 'mic' => $mic['name'], 'source' => $mic['source'], 'rig' => $signal['rig'] ?? []];
                }
            }
        }

        return $steps;
    }

    /**
     * @param list<string> $existing
     */
    private static function highest(string $prefix, array $existing): int
    {
        $n = 0;
        foreach ($existing as $name) {
            if (preg_match('/^'.preg_quote($prefix, '/').'-(\d+)$/', $name, $m)) {
                $n = max($n, (int) $m[1]);
            }
        }

        return $n;
    }
}
