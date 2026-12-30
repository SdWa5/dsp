<?php

declare(strict_types=1);

namespace App\Docs;

use App\Measurement\Response;
use App\Stack\DashedLine;
use App\Stack\Stack;
use App\Stack\StackCharts;
use App\Tuning\Report\Hall\HallHires;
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
 * The graphs of the speaker pages in SdWa5/3d: what one cabinet and its group in our stack measured, and the filters it
 * gets there. The speaker of the page has its colour from the rig pages, the others are grey. A page loads a graph as a
 * picture, which takes no colours from the page, so each has a twin for a light ground, `<name>-light`.
 *
 * @phpstan-type Points list<array{float, float}>
 * @phpstan-type Curve array{label: string, color: string|null, parts: list<Points>, dashed?: bool, dots?: bool}
 * @phpstan-type Frame array{float|int, int, int, int}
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

    /** Frames: lowest frequency, lowest and highest dB, step of the grid. Levels share one, and the groups in two rooms
     *  another, so that two of them compare by eye */
    private const LEVEL = [SessionReport::PLOT_FROM_HZ, -30, 10, 10];
    private const GROUPS = [SessionReport::PLOT_FROM_HZ, -20, 30, 10];
    private const CHANGE = [1000, -6, 6, 2];

    /** Column of the table with the subs at 1 m, by speaker page */
    private const SUBS = ['achenbach-18' => 'Achenbach 18', 'flexy-folded-horn-hybrid' => 'Flexy', 'skram' => 'SKRAM'];

    /**
     * @param string    $measurements docs/measurements.html, whose table holds the subs at 1 m
     * @param HallHires $stands       the hall with the microphones on stands
     *
     * @return array<string, string> SVG by file name without extension
     */
    public static function draw(string $measurements, HallTakes $hall, HallHires $stands, HallHires $krampustek, HallParamChecks $checks, Stack $stack): array
    {
        $graphs = [];
        foreach ([...self::levels($measurements), ...self::hall($hall), ...self::groups($stands, $krampustek), ...self::centre($krampustek), ...self::vents($checks), ...self::horns($checks), ...self::filters($stack)] as $name => $graph) {
            foreach (self::THEMES as $end => $theme) {
                $graphs[$name.$end] = self::svg($graph[1], $graph[0], $graph[2] ?? self::LEVEL, $theme);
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
     * What stood in our stack in the hall and at Krampustek, each group playing alone through the same filters. Every
     * microphone counts against the tops at its own spot from 1 to 4 kHz, so the two rooms compare.
     *
     * @return array<string, array{float, list<Curve>, Frame}>
     */
    private static function groups(HallHires $stands, HallHires $krampustek): array
    {
        $graphs = [];
        foreach ([
            'stack' => [$stands, ['2 SKRAM' => 'skram-both-wiz', '2 Flexy' => 'flexy-both-wiz', '2 tops' => 'tops-eq-wiz']],
            'krampustek' => [$krampustek, ['2 SKRAM' => 'skram-before', '12 Flexy' => 'flexy-before', '2 tops' => 'tops-before']],
        ] as $place => [$takes, $sets]) {
            $zero = $sets['2 tops'];
            $curves = [];
            foreach ($sets as $label => $set) {
                $level = self::spots(static fn (int $input): Response => $takes->curve($set, $input)->shift(-$takes->curve($zero, $input)->mean(1000, 4000)));
                $curves[] = ['label' => $label, 'color' => null, 'parts' => self::piece($level, self::GROUPS[1])];
            }
            [$skram, $flexy, $tops] = $curves;
            $tops['dashed'] = true;
            $graphs["flexy-folded-horn-hybrid-$place"] = [SessionReport::PLOT_TO_HZ, [['color' => MeasurementCharts::FLEXY] + $flexy, $skram, $tops], self::GROUPS];
            $graphs["skram-$place"] = [SessionReport::PLOT_TO_HZ, [['color' => MeasurementCharts::SKRAM] + $skram, $flexy, $tops], self::GROUPS];
        }

        return $graphs;
    }

    /**
     * Our own top alone as the centre at Krampustek, where its high way stayed silent, beside one of the factory. It
     * played about 10 dB louder, probably by the gain of its amplifier, so each counts against the mean of its low way.
     *
     * @return array<string, array{float, list<Curve>}>
     */
    private static function centre(HallHires $krampustek): array
    {
        $level = static function (string $set) use ($krampustek): array {
            $mean = self::spots(static fn (int $input): Response => $krampustek->curve($set, $input));

            return self::piece($mean->shift(-$mean->mean(250, 1600)), self::LEVEL[1]);
        };

        return ['self-built-top-2x12-krampustek' => [SessionReport::PLOT_TO_HZ, [
            ['label' => 'SdWa5 2×12″ as centre', 'color' => MeasurementCharts::TOP, 'parts' => $level('center-2')],
            ['label' => 'one Tecnare M2122', 'color' => null, 'parts' => $level('top-l')],
        ]]];
    }

    /**
     * The mean power of the three microphones, smoothed over a third of an octave.
     *
     * @param callable(int): Response $curve of one input
     */
    private static function spots(callable $curve): Response
    {
        return Response::average(array_map($curve, array_keys(HallTakes::MICS)))->smooth(1 / 3);
    }

    /**
     * The piece of a curve above $floor that holds its highest level. What lies apart from it is the noise of the room.
     *
     * @return list<Points>
     */
    private static function piece(Response $response, int $floor): array
    {
        $pieces = StackCharts::above(self::points($response), $floor);
        $highest = static fn (array $points): float => max($floor, ...array_column($points, 1));
        usort($pieces, static fn (array $a, array $b): int => $highest($b) <=> $highest($a));

        return \array_slice($pieces, 0, 1);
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
            $curves[] = ['label' => $name, 'color' => MeasurementCharts::SKRAM, 'parts' => [self::points($mean->shift(-$zero))], 'dashed' => [] !== $curves];
        }

        return ['skram-vents' => [200, $curves]];
    }

    /**
     * Our own top alone in the hall with and without its printed HF horns: its level with the sound of the room, the
     * mean power of the three microphones, and what the horns change in the direct sound. It stood left of the stack,
     * so M1 and M2 were near its axis and M3 to its side.
     *
     * @return array<string, array{0: float, 1: list<Curve>, 2?: Frame}>
     */
    private static function horns(HallParamChecks $checks): array
    {
        $curve = static function (string $label, string $mic) use ($checks): Response {
            $curve = $checks->curve('hf-horns', $mic, $label);
            $hz = array_column($curve, 0);

            return new Response($hz, HallHires::smooth($hz, array_column($curve, 1)));
        };
        $room = static fn (string $horns): Response => Response::average(array_map(static fn (string $mic): Response => $curve("room, $horns", $mic), ['M1', 'M2', 'M3']));
        $change = static fn (string $mic): Response => $curve('direct sound, with HF horns', $mic)->minus($curve('direct sound, without HF horns', $mic));
        $with = $room('with HF horns');
        $zero = $with->mean(250, 2500);

        return [
            'self-built-top-2x12-horns' => [SessionReport::PLOT_TO_HZ, [
                ['label' => 'with HF horns', 'color' => MeasurementCharts::TOP, 'parts' => [self::points($with->shift(-$zero))]],
                ['label' => 'without', 'color' => MeasurementCharts::TOP, 'parts' => [self::points($room('without HF horns')->shift(-$zero))], 'dashed' => true],
            ]],
            'self-built-top-2x12-horns-direct' => [SessionReport::PLOT_TO_HZ, [
                ['label' => 'near the axis', 'color' => MeasurementCharts::TOP, 'parts' => [self::points(Response::average([$change('M1'), $change('M2')]))]],
                ['label' => 'to the side', 'color' => MeasurementCharts::TOP, 'parts' => [self::points($change('M3'))], 'dashed' => true],
                ['label' => 'without HF horns', 'color' => null, 'parts' => [self::points(new Response([1000, SessionReport::PLOT_TO_HZ], [0, 0]))]],
            ], self::CHANGE],
        ];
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
     * @return Points
     */
    private static function points(Response $response): array
    {
        return array_map(static fn (float $hz, float $db): array => [log10($hz), $db], $response->freqs, $response->db);
    }

    /**
     * @param list<Curve>                                        $curves the first one lies on top
     * @param Frame                                              $frame
     * @param array{ground: string, ink: string, others: string} $theme
     */
    private static function svg(array $curves, float $toHz, array $frame, array $theme): string
    {
        [$fromHz, $floor, $ceiling, $step] = $frame;
        $lines = [];
        foreach (array_reverse($curves) as $curve) {
            $color = $curve['color'] ?? $theme['others'];
            foreach ($curve['parts'] as $part) {
                // The band of 2.5 kHz lies at 2511.9 Hz
                $part = array_values(array_filter($part, static fn (array $point): bool => $point[0] <= log10($toHz * 1.01)));
                foreach (StackCharts::above($part, $floor) as $points) {
                    if ($curve['dots'] ?? false) {
                        $points = array_map(static fn (array $point): Point => new Point($point[0], $point[1], color: $color, size: SessionCharts::DOT), $points);
                    }
                    $size = null === $curve['color'] ? SessionCharts::THIN : SessionCharts::THICK;
                    $lines[] = $curve['dashed'] ?? false ? new DashedLine($points, size: $size, color: $color) : new Line($points, size: $size, color: $color);
                }
            }
        }
        $ticks = array_values(array_filter([20, 50, 100, 200, 500, 1000, 2000, 5000, 10000, 20000], static fn (int $hz): bool => $hz >= $fromHz && $hz <= $toHz));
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
            grid: new Grid(lines: intdiv($ceiling - $floor, $step)),
            yAxis: new YAxis(minValue: $floor, maxValue: $ceiling, fontSize: self::FONT_SIZE, characterSize: 9, labelMargin: 9, formatter: fn (float $db): string => SessionReport::number($db)),
            xAxis: new XAxis(data: array_map('log10', $ticks), minValue: log10($fromHz), maxValue: log10($toHz), fontSize: self::FONT_SIZE, formatter: $label),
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
