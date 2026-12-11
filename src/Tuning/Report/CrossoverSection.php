<?php

namespace App\Tuning\Report;

use App\Tuning\SessionCharts;

/**
 * Crossover and alignment: the 2 kHz crossover, a planted polarity flip and delay, and their fixes.
 */
final class CrossoverSection implements ReportSection
{
    /**
     * The crossover and alignment takes of 2026-12-10: LK −24 at 2 kHz, low on Out1, high on Out2.
     */
    private const CROSSOVER = [
        'xo' => ['xo-1', 'xo-2', 'xo-3'],
        'flip' => ['xo-flip-1', 'xo-flip-2', 'xo-flip-3'],
        'fixed-flip' => ['xo-fixed-flip-1', 'xo-fixed-flip-2', 'xo-fixed-flip-3'],
        'delay' => ['xo-delay-1', 'xo-delay-2', 'xo-delay-3'],
        'fixed-delay' => ['xo-fixed-delay-1', 'xo-fixed-delay-2', 'xo-fixed-delay-3'],
    ];

    /**
     * A 2 kHz crossover between the Bose boxes, then a planted polarity flip and a planted delay on the high side,
     * each fixed by the step's own proposal: one panel per test, 3 takes per set.
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>}
     */
    public function build(SessionTakes $takes): array
    {
        $section = Sections::section(
            'crossover',
            'Crossover and alignment',
            'The crossover panel shows low falling and high rising through 2 kHz. In the polarity and delay panels the fixed sum should lie on the crossover sum, the planted error below it.',
            'Bose pair at the headset mic, Master 0 dB. LK −24 at 2 kHz: lpf on Out1 (left box), hpf on Out2 (right box), written with tune set; the boxes stand 1 m apart, so this tests the filters and the steps, not one two-way speaker. Polarity: Out2 inverted, then tune phase and apply. Delay: Out2 48 samples (1.0 ms) late, then tune align --runs=3 and apply. 1/12-octave smoothed |H|, mean over 3 takes with a ±1 SD band, zoom on 1 to 8 kHz below. Takes xo, xo-flip, xo-fixed-flip, xo-delay, xo-fixed-delay, 1 to 3 each.',
        );
        $names = array_merge(...array_values(self::CROSSOVER));
        if (!$takes->has($names)) {
            return [...$section, 'note' => 'No crossover takes in these directories.'];
        }
        $sets = self::CROSSOVER;
        $panels = [
            ['title' => 'Crossover', 'svg' => Sections::bandChart($takes, [[$sets['xo'], 0, SessionCharts::OUT1], [$sets['xo'], 1, SessionCharts::OUT2], [$sets['xo'], 2, SessionCharts::MARK]])],
            ['title' => 'Polarity', 'svg' => Sections::bandChart($takes, [[$sets['xo'], 2, SessionCharts::MARK], [$sets['flip'], 2, SessionCharts::OUT2], [$sets['fixed-flip'], 2, SessionCharts::OUT1]])],
            ['title' => 'Delay', 'svg' => Sections::bandChart($takes, [[$sets['xo'], 2, SessionCharts::MARK], [$sets['delay'], 2, SessionCharts::OUT2], [$sets['fixed-delay'], 2, SessionCharts::OUT1]])],
        ];
        $base = $takes->sumMean($sets['xo']);
        $result = \sprintf(
            'Sum at 1 to 4 kHz against the crossover alone: polarity flip %s dB, fixed %s dB; delay %s dB, fixed %s dB.',
            Sections::signed($takes->sumMean($sets['flip']) - $base),
            Sections::signed($takes->sumMean($sets['fixed-flip']) - $base),
            Sections::signed($takes->sumMean($sets['delay']) - $base),
            Sections::signed($takes->sumMean($sets['fixed-delay']) - $base),
        );

        return [...$section, 'result' => $result, 'panels' => $panels, 'legend' => [
            Sections::key(SessionCharts::MARK, 'Crossover sum (polarity, delay: reference)'),
            Sections::key(SessionCharts::OUT1, 'Low alone (Out1) / fixed'),
            Sections::key(SessionCharts::OUT2, 'High alone (Out2) / planted error'),
        ]];
    }
}
