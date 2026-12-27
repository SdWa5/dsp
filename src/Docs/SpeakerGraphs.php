<?php

declare(strict_types=1);

namespace App\Docs;

use App\Measurement\Response;
use App\Stack\DashedLine;
use App\Stack\Stack;
use App\Stack\StackCharts;
use App\Tuning\Report\Hall\HallParamChecks;
use App\Tuning\Report\Hall\HallTakes;
use App\Tuning\SessionCharts;
use App\Tuning\SessionReport;
use Maantje\Charts\Chart;
use Maantje\Charts\Grid;
use Maantje\Charts\Line\Line;
use Maantje\Charts\Line\Lines;
use Maantje\Charts\Line\Point;
use Maantje\Charts\XAxis;
use Maantje\Charts\YAxis;

/**
 * The graphs of the speaker pages in SdWa5/3d: what one cabinet measured, and the filters it gets in our system. The
 * speaker of the page has its colour from the rig pages, the others are grey. A page loads a graph as a picture, which
 * takes no colours from the page, so each has a twin for a light ground, `<name>-light`.
 *
 * @phpstan-type Points list<array{float, float}>
 * @phpstan-type Curve array{label: string, color: string|null, parts: list<Points>, dashed?: bool, dots?: bool}
 */
final class SpeakerGraphs
{
    /** Small, so that its text stays readable where a phone shrinks the picture to its own width */
    private const WIDTH = 520;
    private const HEIGHT = 320;
    private const FONT_SIZE = 16;
    /** Arial and Liberation Sans have the same widths, and the legend is laid out by them */
    private const FONT = 'Arial, Liberation Sans, sans-serif';

    /** Ground, text and muted text of sdwa5.org, by the end of the file name */
    private const THEMES = [
        '' => ['ground' => '#08080c', 'ink' => '#e8e8f0', 'others' => '#9d9db0'],
        '-light' => ['ground' => '#f5f5f8', 'ink' => '#101018', 'others' => '#77778a'],
    ];

    /** Range of every graph in dB, so that two of them compare by eye */
    private const FLOOR = -30;
    private const CEILING = 10;
    private const STEP = 10;

    /** Column of the table with the subs at 1 m, by speaker page */
    private const SUBS = ['achenbach-18' => 'Achenbach 18', 'flexy-folded-horn-hybrid' => 'Flexy', 'skram' => 'SKRAM'];

    /**
     * @param string $measurements docs/measurements.html, whose table holds the subs at 1 m
     *
     * @return array<string, string> SVG by file name without extension
     */
    public static function draw(string $measurements, HallTakes $hall, HallParamChecks $checks, Stack $stack): array
    {
        $graphs = [];
        foreach ([...self::levels($measurements), ...self::hall($hall), ...self::vents($checks), ...self::filters($stack)] as $name => [$toHz, $curves]) {
            foreach (self::THEMES as $end => $theme) {
                $graphs[$name.$end] = self::svg($curves, $toHz, $theme);
            }
        }

        return $graphs;
    }

    /**
     * Each sub of the table with the two others.
     *
     * @return array<string, array{float, list<Curve>}> highest frequency and curves by graph
     */
    private static function levels(string $measurements): array
    {
        $graphs = [];
        $subs = MeasurementCharts::subLevels($measurements);
        foreach (self::SUBS as $page => $own) {
            $curves = [['label' => $own, 'color' => $subs[$own]['color'], 'parts' => [$subs[$own]['points']], 'dots' => true]];
            foreach (array_diff_key($subs, [$own => null]) as $name => $sub) {
                $curves[] = ['label' => $name, 'color' => null, 'parts' => [$sub['points']], 'dashed' => \count($curves) > 1];
            }
            $graphs[$page.'-level'] = [2500, $curves];
        }

        return $graphs;
    }

    /**
     * Single cabinets one after the other on the same spot of the hall, at the same level from the same amplifier: a
     * Flexy and a SKRAM without their low-pass, and our own top beside two of the factory through the same filters.
     *
     * @return array<string, array{float, list<Curve>}>
     */
    private static function hall(HallTakes $hall): array
    {
        $subs = self::takes($hall, ['flexy-5-raw', 'skram-2-raw'], 40, 125);
        $tops = self::takes($hall, ['tec-1', 'tec-2', 'tec-3-nohorn'], 250, 2500);

        return [
            'flexy-folded-horn-hybrid-hall' => [2500, [
                ['label' => 'Flexy', 'color' => MeasurementCharts::FLEXY, 'parts' => $subs['flexy-5-raw']],
                ['label' => 'SKRAM', 'color' => null, 'parts' => $subs['skram-2-raw']],
            ]],
            'skram-hall' => [2500, [
                ['label' => 'SKRAM', 'color' => MeasurementCharts::SKRAM, 'parts' => $subs['skram-2-raw']],
                ['label' => 'Flexy', 'color' => null, 'parts' => $subs['flexy-5-raw']],
            ]],
            'self-built-top-2x12-hall' => [SessionReport::PLOT_TO_HZ, [
                ['label' => 'SdWa5 2×12″ without HF horns', 'color' => MeasurementCharts::TOP, 'parts' => $tops['tec-3-nohorn']],
                ['label' => 'two Tecnare M2122', 'color' => null, 'parts' => [...$tops['tec-1'], ...$tops['tec-2']]],
            ]],
        ];
    }

    /**
     * The SKRAM alone in the hall with its four vents open, as it plays, and with two of them closed. Both went through
     * the filters of the show. A curve is the mean power of the three microphones, smoothed over a third of an octave.
     *
     * @return array<string, array{float, list<Curve>}>
     */
    private static function vents(HallParamChecks $checks): array
    {
        $zero = null;
        $curves = [];
        foreach (['four vents open' => 'measured SKRAM open (skram-now)', 'two of them closed' => 'measured SKRAM blocked (skram-blocked)'] as $name => $label) {
            $spots = array_map(static function (string $mic) use ($checks, $label): Response {
                $curve = $checks->curve('skram-tuning', $mic, $label);

                return new Response(array_column($curve, 0), array_column($curve, 1));
            }, ['M1', 'M2', 'M3']);
            $mean = Response::average($spots)->smooth(1 / 3);
            $zero ??= $mean->mean(40, 125);
            $points = array_map(static fn (float $hz, float $db): array => [log10($hz), $db - $zero], $mean->freqs, $mean->db);
            $curves[] = ['label' => $name, 'color' => MeasurementCharts::SKRAM, 'parts' => [$points], 'dashed' => [] !== $curves];
        }

        return ['skram-vents' => [200, $curves]];
    }

    /**
     * The filters of the Settings page, those of the speaker in colour.
     *
     * @return array<string, array{float, list<Curve>}>
     */
    private static function filters(Stack $stack): array
    {
        $curves = [];
        foreach (StackCharts::curves($stack) as $name => $ways) {
            $curves[str_starts_with($name, 'Top ') ? 'tops' : $name][] = array_column($ways, 'db');
        }
        $curves = array_map(static fn (array $parts): array => array_merge(...$parts), $curves);

        return [
            'flexy-folded-horn-hybrid-filters' => [SessionReport::PLOT_TO_HZ, [
                ['label' => 'Flexy', 'color' => MeasurementCharts::FLEXY, 'parts' => $curves['Flexy']],
                ['label' => 'SKRAM and tops', 'color' => null, 'parts' => [...$curves['SKRAM'], ...$curves['tops']]],
            ]],
            'skram-filters' => [SessionReport::PLOT_TO_HZ, [
                ['label' => 'SKRAM', 'color' => MeasurementCharts::SKRAM, 'parts' => $curves['SKRAM']],
                ['label' => 'Flexy and tops', 'color' => null, 'parts' => [...$curves['Flexy'], ...$curves['tops']]],
            ]],
            'self-built-top-2x12-filters' => [SessionReport::PLOT_TO_HZ, [
                ['label' => 'tops, low and high way', 'color' => MeasurementCharts::TOP, 'parts' => $curves['tops']],
                ['label' => 'subs', 'color' => null, 'parts' => [...$curves['SKRAM'], ...$curves['Flexy']]],
            ]],
        ];
    }

    /**
     * Takes in third octaves against the mean of the first one from $fromHz to $toHz. Each is the mean power of the
     * three microphones on the floor, because a single one says more about its spot than about the cabinet, and breaks
     * where one of them heard too little of the signal.
     *
     * @param list<string> $takes
     *
     * @return array<string, list<Points>>
     */
    private static function takes(HallTakes $hall, array $takes, float $fromHz, float $toHz): array
    {
        $zero = null;
        $curves = [];
        foreach ($takes as $take) {
            $spots = array_map(static fn (int $input): array => $hall->transfer($take, $input)['bands'] ?? [], array_keys(HallTakes::MICS));
            $mean = Response::average(array_map(static fn (array $bands): Response => new Response(array_column($bands, 'hz'), array_column($bands, 'db')), $spots));
            // The takes name the exact bands, such as 125.9 Hz for 125 Hz
            $zero ??= $mean->mean($fromHz * 0.9, $toHz * 1.1);
            $coherence = array_map(min(...), ...array_map(static fn (array $bands): array => array_column($bands, 'coherence'), $spots));
            $parts = [[]];
            foreach ($mean->freqs as $i => $hz) {
                if ($coherence[$i] < HallTakes::COHERENT) {
                    $parts[] = [];
                } else {
                    $parts[array_key_last($parts)][] = [log10($hz), $mean->db[$i] - $zero];
                }
            }
            $curves[$take] = array_values(array_filter($parts));
        }

        return $curves;
    }

    /**
     * @param list<Curve>                                        $curves the first one lies on top
     * @param array{ground: string, ink: string, others: string} $theme
     */
    private static function svg(array $curves, float $toHz, array $theme): string
    {
        $lines = [];
        foreach (array_reverse($curves) as $curve) {
            $color = $curve['color'] ?? $theme['others'];
            foreach ($curve['parts'] as $part) {
                // The band of 2.5 kHz lies at 2511.9 Hz
                $part = array_values(array_filter($part, static fn (array $point): bool => $point[0] <= log10($toHz * 1.01)));
                foreach (StackCharts::above($part, self::FLOOR) as $points) {
                    if ($curve['dots'] ?? false) {
                        $points = array_map(static fn (array $point): Point => new Point($point[0], $point[1], color: $color, size: SessionCharts::DOT), $points);
                    }
                    $size = null === $curve['color'] ? SessionCharts::THIN : SessionCharts::THICK;
                    $lines[] = $curve['dashed'] ?? false ? new DashedLine($points, size: $size, color: $color) : new Line($points, size: $size, color: $color);
                }
            }
        }
        $ticks = array_values(array_filter([20, 50, 100, 200, 500, 1000, 2000, 5000, 10000, 20000], static fn (int $hz): bool => $hz <= $toHz));
        // The highest one carries the unit
        $label = function (float $logHz) use ($toHz): string {
            $hz = SessionReport::hz($logHz);
            if ($logHz <= log10($toHz / 1.9)) {
                return $hz;
            }

            return str_ends_with($hz, 'k') ? substr($hz, 0, -1).' kHz' : $hz.' Hz';
        };
        $chart = new Chart(
            width: self::WIDTH,
            height: self::HEIGHT,
            background: $theme['ground'],
            color: $theme['ink'],
            fontSize: self::FONT_SIZE,
            fontFamily: self::FONT,
            grid: new Grid(lines: intdiv(self::CEILING - self::FLOOR, self::STEP)),
            yAxis: new YAxis(minValue: self::FLOOR, maxValue: self::CEILING, fontSize: self::FONT_SIZE, characterSize: 9, labelMargin: 9, formatter: fn (float $db): string => SessionReport::number($db)),
            xAxis: new XAxis(data: array_map('log10', $ticks), minValue: log10(SessionReport::PLOT_FROM_HZ), maxValue: log10($toHz), fontSize: self::FONT_SIZE, formatter: $label),
            series: [new Lines($lines)],
            leftMargin: -20,
            rightMargin: 28,
            bottomMargin: 36,
            topMargin: 44,
        );
        $svg = $chart->render();
        $x = $chart->left();
        $legend = \sprintf('<text x="%d" y="22" text-anchor="end">dB</text>', $x - 10);
        foreach ($curves as $curve) {
            $legend .= \sprintf(
                '<path d="M%d 16h24" fill="none" stroke="%s" stroke-width="%d"%s/><text x="%d" y="22">%s</text>',
                $x,
                $curve['color'] ?? $theme['others'],
                null === $curve['color'] ? SessionCharts::THIN : SessionCharts::THICK,
                $curve['dashed'] ?? false ? ' stroke-dasharray="6 4"' : '',
                $x + 32,
                $curve['label'],
            );
            $x += 52 + self::textWidth($curve['label']);
        }
        $legend = \sprintf('<g fill="%s" font-family="%s" font-size="%d">%s</g>', $theme['ink'], self::FONT, self::FONT_SIZE, $legend);

        return self::tidy(str_replace('</svg>', $legend."\n</svg>\n", $svg));
    }

    /**
     * Width of a label in Arial, close enough to space the legend.
     */
    private static function textWidth(string $label): int
    {
        $narrow = preg_match_all('/[ ,.fijlrt]/', $label);
        $wide = preg_match_all('/[A-Zmw]/', $label);

        return (int) round(self::FONT_SIZE * (0.55 * mb_strlen($label) - 0.27 * $narrow + 0.17 * $wide));
    }

    /**
     * Numbers to a tenth of a pixel, which halves the file and is the same on every machine, and no indentation.
     */
    private static function tidy(string $svg): string
    {
        $svg = (string) preg_replace_callback('/-?\d+\.\d{2,}/', static fn (array $match): string => (string) round((float) $match[0], 1), $svg);

        return ltrim((string) preg_replace('/\s*\n\s*/', "\n", $svg));
    }
}
