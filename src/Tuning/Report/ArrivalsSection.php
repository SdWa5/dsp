<?php

namespace App\Tuning\Report;

use App\Tuning\SessionCharts;
use App\Tuning\SessionReport;
use App\Tuning\Statistics;
use Maantje\Charts\Annotations\XAxis\XAxisLineAnnotation;
use Maantje\Charts\Chart;
use Maantje\Charts\Grid;
use Maantje\Charts\Line\Line;
use Maantje\Charts\Line\Lines;
use Maantje\Charts\Line\Point;
use Maantje\Charts\XAxis;
use Maantje\Charts\YAxis;

/**
 * Arrivals: Out2 minus Out1 by first sound and by loudest moment per take, against the tape measure.
 */
final class ArrivalsSection implements ReportSection
{
    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, verdict?: string}
     */
    public function build(SessionTakes $takes): array
    {
        $measured = null !== $takes->geometryOffset || [] !== array_filter($takes->offsets, 'is_float');
        $section = Sections::section('arrivals', 'Arrivals', 'One dot per take; 0 means the sound arrives when the tape measure says. Upper chart: first sound, lower chart: loudest moment.', \sprintf(
            'Each take plays Out1 alone, then Out2 alone, and times when the sound of each box reaches the mic. A dot is how much later Out2 arrived than Out1, minus what the tape measure predicts for the take\'s mic position (%s). The time is read two ways, one chart each: the first sound of the box (upper chart, what align uses since 1.6.0) and its loudest moment (lower chart), which for Out1 is a wall reflection ca. 7 ms after its direct sound. 48 samples are 1 ms. One row per take group; the dots of a row are nudged up or down only so they do not hide each other, and the bar under them spans their mean ± s, s the sample standard deviation, its end ticks meeting when s is 0. Crossover takes (c1-xo) add the delay of the 2520 Hz filters. p1-align-* stood at R1 and p2-align-* at R2 of session B run 2 (Home rig); a2-full, a3-cut and c1-xo are session A.',
            $measured ? self::predictions($takes) : 'no geometry reading yet, so 0',
        ));
        $rows = $missing = $groups = [];
        foreach ($takes->takes as $name => $take) {
            // Only takes with nothing planted; a planted delay such as c3-xo-d12's would read as an arrival
            if (!self::twoWays($take) || (!preg_match(SessionReport::ALIGN_TAKES, $name) && !preg_match('/^[a-z]\d*-full-\d+$/', $name))) {
                continue;
            }
            [$a, $b] = [$take['shots'][0]['transfer'], $take['shots'][1]['transfer']];
            if (!isset($a['onset'], $b['onset'])) {
                $missing[] = $name;
                continue;
            }
            $group = Sections::group($name);
            $reference = $takes->offsets[(string) strstr($name, '-', true)] ?? $takes->geometryOffset ?? 0.0;
            $onset = $b['onset'] - $a['onset'] - $reference;
            $groups[$group]['first sound'][] = $onset;
            $row = \sprintf('%s: first sound %s', $name, Sections::signed($onset, 0));
            if (isset($a['delay'], $b['delay'])) {
                $peak = $b['delay'] - $a['delay'] - $reference;
                $groups[$group]['loudest'][] = $peak;
                $row .= \sprintf(', loudest %s', Sections::signed($peak, 0));
            }
            $rows[] = $row;
        }
        if ([] === $rows) {
            return [...$section, 'note' => 'No take with an onset on both ways.'];
        }
        $svg = $stats = $means = [];
        foreach (['first sound' => SessionCharts::OUT1, 'loudest' => SessionCharts::OUT2] as $measure => $color) {
            $byGroup = array_filter(array_map(static fn (array $g): array => $g[$measure] ?? [], $groups));
            $svg[] = self::stripChart($measure, $byGroup, $color);
        }
        foreach (['first sound' => 'First sound, mean ± s from the tape-measure prediction: ', 'loudest' => 'Loudest moment: '] as $measure => $lead) {
            $parts = [];
            foreach ($groups as $group => $byMeasure) {
                if (!isset($byMeasure[$measure])) {
                    continue;
                }
                [$mean, $sigma] = Statistics::meanAndSigma($byMeasure[$measure]);
                $means[$measure][] = $mean;
                $count = \count($byMeasure[$measure]);
                $parts[] = \sprintf('%s %s ± %.1f%s (%d %s)', $group, Sections::signed($mean), $sigma, [] === $parts ? ' samples' : '', $count, 1 === $count ? 'take' : 'takes');
            }
            if ([] !== $parts) {
                $stats[] = $lead.implode(', ', $parts).'.';
            }
        }
        if ([] !== $missing) {
            $stats[] = 'No clear arrival: '.implode(', ', $missing).'.';
        }

        return [
            ...$section,
            'result' => implode(' ', $stats),
            'verdict' => isset($means['first sound']) ? \sprintf(
                'The first sound arrives %s to %s samples from the tape-measure prediction, as the mean of each of %d take groups.',
                Sections::signed(min($means['first sound'])),
                Sections::signed(max($means['first sound'])),
                \count($means['first sound']),
            ) : implode(' ', $stats),
            'svg' => implode('', $svg),
            'list' => $rows,
            'legend' => [
                Sections::key(SessionCharts::OUT1, 'first sound of a box (onset), one dot per take', 'dot'),
                Sections::key(SessionCharts::OUT2, 'loudest moment (peak), one dot per take', 'dot'),
                Sections::key(SessionCharts::MARK, 'mean ± s of the take group, under its dots'),
                Sections::key(SessionCharts::MARK, $measured ? 'tape-measure prediction' : 'zero', 'dash'),
            ],
        ];
    }

    /**
     * Shots 0 and 1 play one different output each.
     *
     * @param array<string, mixed> $take
     */
    private static function twoWays(array $take): bool
    {
        $outputs = array_map(static fn (array $shot): array => (array) ($shot['outputs'] ?? []), \array_slice($take['shots'], 0, 2));

        return 2 === \count($outputs) && 1 === \count($outputs[0]) && 1 === \count($outputs[1]) && $outputs[0] !== $outputs[1];
    }

    /**
     * The tape-measure predictions of the arrivals caption, the default geometry first, then one per position.
     */
    private static function predictions(SessionTakes $takes): string
    {
        $parts = [];
        if (null !== $takes->geometryOffset) {
            $parts[] = \sprintf('Out2 is farther from the mic, %s samples', Sections::signed($takes->geometryOffset, 0));
        }
        foreach ($takes->offsets as $prefix => $offset) {
            if (null !== $offset) {
                $parts[] = \sprintf('%s-* takes %s samples', $prefix, Sections::signed($offset, 0));
            }
        }

        return implode('; ', $parts);
    }

    /**
     * One row per take group: a dot per take, nudged apart vertically, and under them a bar from mean − s to
     * mean + s with end ticks; x is the deviation in samples, zero dashed.
     *
     * @param array<string, non-empty-list<float>> $byGroup values by take group, first group on top
     */
    private static function stripChart(string $measure, array $byGroup, string $color): string
    {
        $names = array_keys($byGroup);
        $count = \count($names);
        $series = $ends = [0.0];
        $lines = [];
        foreach ($names as $i => $group) {
            $y = $count - 1 - $i;
            $values = $byGroup[$group];
            [$mean, $sigma] = Statistics::meanAndSigma($values);
            $level = $y - 0.3;
            $lines[] = new Line([[$mean - $sigma, $level], [$mean + $sigma, $level]], size: SessionCharts::THICK, color: $color);
            foreach ([$mean - $sigma, $mean + $sigma] as $end) {
                $lines[] = new Line([[$end, $level - 0.07], [$end, $level + 0.07]], size: SessionCharts::THIN, color: $color);
            }
            $dots = [];
            foreach ($values as $k => $value) {
                $dots[] = new Point($value, $y + 0.05 + (\count($values) > 1 ? ($k / (\count($values) - 1) - 0.5) * 0.24 : 0.0), $color, SessionCharts::DOT);
            }
            $lines[] = new Line($dots, size: 0);
            array_push($series, ...$values);
            array_push($ends, $mean - $sigma, $mean + $sigma);
        }
        $all = [...$series, ...$ends];
        [$low, $high, $steps] = SessionCharts::niceRange(min($all) - 2, max($all) + 2);
        $step = ($high - $low) / $steps;
        $ticks = array_map(static fn (int $i): float => $low + $i * $step, range(0, $steps));
        $label = fn (float $y): string => abs($y - round($y)) > 0.01 ? '' : ($names[$count - 1 - (int) round($y)] ?? '');

        return (new Chart(
            width: SessionCharts::WIDTH,
            height: 110 + 70 * $count,
            background: null,
            color: 'currentColor',
            fontSize: 13,
            fontFamily: 'Inter, sans-serif',
            grid: new Grid(lines: 2 * $count),
            yAxis: new YAxis(minValue: -0.5, maxValue: $count - 0.5, labelMargin: 60, formatter: $label),
            xAxis: new XAxis(data: $ticks, title: \sprintf('%s: Out2 later than predicted, samples (48 = 1 ms)', ucfirst($measure)), minValue: $low, maxValue: $high, annotations: [new XAxisLineAnnotation(x: 0.0, color: SessionCharts::MARK, size: 1, dash: '4 4', labelBackgroundColor: 'none')], formatter: fn (float $v): string => SessionReport::number($v)),
            series: [new Lines($lines)],
            bottomMargin: 55,
        ))->render();
    }
}
