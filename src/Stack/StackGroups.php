<?php

declare(strict_types=1);

namespace App\Stack;

/**
 * The settings of a stack with one row per speaker group: the two tops share a row per way while their settings agree.
 * The rows of the stages are StackPath::rows().
 *
 * @phpstan-type Row array{group: string, gain: string, polarity: string, delay: string, hpf: string, lpf: string, eq: string, limiter: string, output: string}
 */
final class StackGroups
{
    /** What a row holds beside its group, with the name of the setting */
    public const SETTINGS = [
        'gain' => 'Gain',
        'polarity' => 'Polarity',
        'delay' => 'Delay',
        'hpf' => 'High-pass',
        'lpf' => 'Low-pass',
        'eq' => 'EQ',
        'limiter' => 'Limiter',
        'output' => 'Output',
    ];

    /** The filter alignments as the 8x8 (LK, BL, BW) and the DCX2496 (lr, bes, but) name them */
    private const ALIGNMENTS = ['LK' => 'LR', 'lr' => 'LR', 'BL' => 'BL', 'bes' => 'BL', 'BW' => 'BW', 'but' => 'BW'];

    /** A top's path label, such as "Top L · Left Low": its side and, from the DCX output's name, its way */
    private const TOP = '/^Top ([LR]) · .*\b(Low|Hi)$/';

    /**
     * @return list<Row>
     */
    public static function rows(Stack $stack): array
    {
        return array_values(self::merged(self::single($stack)));
    }

    /**
     * What differs between two stacks, one row per group and setting. The rows are paired by side and way, not by the
     * path label, because the DCX output that plays a side can change.
     *
     * @return list<array{group: string, setting: string, from: string, to: string}>
     */
    public static function changes(Stack $from, Stack $to): array
    {
        [$before, $after] = [self::single($from), self::single($to)];
        [$mergedBefore, $mergedAfter] = [self::merged($before), self::merged($after)];
        if (array_keys($mergedBefore) === array_keys($mergedAfter)) {
            [$before, $after] = [$mergedBefore, $mergedAfter];
        }

        $changes = [];
        foreach (array_keys($before + $after) as $group) {
            foreach (self::SETTINGS as $key => $setting) {
                $old = $before[$group][$key] ?? '—';
                $new = $after[$group][$key] ?? '—';
                if ($old !== $new) {
                    $changes[] = ['group' => $group, 'setting' => $setting, 'from' => $old, 'to' => $new];
                }
            }
        }

        return $changes;
    }

    /**
     * Gain, polarity and delay come from the row over all stages; the other settings are joined over the stages that
     * set them.
     *
     * @return array<string, Row> one row per path, by group
     */
    private static function single(Stack $stack): array
    {
        $rows = [];
        foreach ($stack->paths() as $path) {
            $group = 1 === preg_match(self::TOP, $path->label, $match)
                ? \sprintf('Top %s, %s way', $match[1], 'Low' === $match[2] ? 'low' : 'high')
                : $path->label;
            $stages = $path->rows();
            $total = array_pop($stages);

            $rows[$group] = [
                'group' => $group,
                'gain' => $total['gain'] ?? '—',
                'polarity' => $total['polarity'] ?? '—',
                'delay' => $total['delay'] ?? '—',
                'hpf' => self::filters($stages, 'hpf'),
                'lpf' => self::filters($stages, 'lpf'),
                'eq' => self::joined(array_column($stages, 'eq')),
                'limiter' => self::joined(array_column($stages, 'limiter')),
                'output' => '8x8 OUT'.$path->output.(null === $path->dcxOutput ? '' : ' to DCX OUT'.$path->dcxOutput),
            ];
        }

        return $rows;
    }

    /**
     * Joins "Top L, low way" and "Top R, low way" to "Tops, low way" while every setting but the output agrees.
     *
     * @param array<string, Row> $rows
     *
     * @return array<string, Row>
     */
    private static function merged(array $rows): array
    {
        $merged = [];
        foreach ($rows as $group => $row) {
            $other = $rows[strtr($group, ['Top L' => 'Top R', 'Top R' => 'Top L'])] ?? $row;
            $same = array_diff_key($row, ['group' => 0, 'output' => 0]) === array_diff_key($other, ['group' => 0, 'output' => 0]);
            if ($other === $row || !$same) {
                $merged[$group] = $row;
                continue;
            }

            $name = preg_replace('/^Top [LR]/', 'Tops', $group) ?? $group;
            $side = substr($group, 0, \strlen('Top L'));
            $output = $side.' '.$row['output'];
            $merged[$name] = [...$row, 'group' => $name, 'output' => isset($merged[$name]) ? $merged[$name]['output'].' · '.$output : $output];
        }

        return $merged;
    }

    /**
     * The corners a path is filtered at. Both devices' names for a filter get one notation, so "LK -24" of the 8x8 and
     * "lr24" of the DCX2496 are both LR24.
     *
     * @param list<array<string, string>> $stages
     */
    private static function filters(array $stages, string $key): string
    {
        return self::joined(preg_replace_callback(
            '/^(LK|BL|BW|lr|bes|but) ?-?(\d+)/',
            static fn (array $name): string => self::ALIGNMENTS[$name[1]].$name[2],
            array_column($stages, $key),
        ));
    }

    /**
     * @param list<string> $cells
     */
    private static function joined(array $cells): string
    {
        $set = array_filter($cells, static fn (string $cell): bool => !\in_array($cell, ['—', 'off', 'Bypass'], true));

        return [] === $set ? '—' : implode(' · ', $set);
    }
}
