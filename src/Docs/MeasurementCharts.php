<?php

declare(strict_types=1);

namespace App\Docs;

use App\Stack\DashedLine;
use App\Tuning\Report\Hall\HallCharts;
use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;
use Maantje\Charts\Chart;
use Maantje\Charts\Line\Line;
use Maantje\Charts\Line\Point;

/**
 * Draws the graphs of docs/measurements.html from the page's own tables, so every number stands only in the Markdown.
 * A graph comes right before its table. A missing heading or table, or a cell without a number, fails the rendering.
 * The tables of the field measurement name takes instead, whose points are in FieldCurves.
 */
final class MeasurementCharts
{
    /** One colour per speaker, the same as on the other pages */
    public const SKRAM = HallCharts::SERIES[0];
    public const FLEXY = HallCharts::SERIES[1];
    public const ACHENBACH = HallCharts::SERIES[4];
    public const TOP = HallCharts::SERIES[2];
    private const WOOFER = HallCharts::SERIES[6];
    private const HORN = HallCharts::SERIES[3];

    /** Heading of the table with one cabinet of each sub, and the colours of its columns */
    private const SUBS = 's2-subs';
    private const SUB_COLORS = [self::SKRAM, self::FLEXY, self::ACHENBACH];

    /**
     * The rendered page with its graphs.
     */
    public static function insert(string $html): string
    {
        $graphs = [
            ['output-gain-at-compressor-ratio-110', 1, self::outputGain(...)],
            ['b5-output-ceiling', 1, self::outputCeiling(...)],
            ['b6-the-image-of-a-working-compressor', 1, self::compressorImage(...)],
            ['b6-the-image-of-a-working-compressor', 3, self::imageInNoise(...)],
            ['limiter-onset', 1, self::limiterOnset(...)],
            [self::SUBS, 1, self::subs(...)],
            ['s2-tecnare-l', 1, self::tecnare(...)],
            ['gain-rider', 1, self::gainRider(...)],
            ['measurement-conditions-and-results', 1, self::finalState(...)],
            ['top-delay-at-three-mic-positions', 1, self::topDelay(...)],
            ['notebook-fan-noise-at-the-headset-2026-12-11', 1, self::fanNoise(...)],
        ];
        foreach ($graphs as [$heading, $number, $draw]) {
            [$offset, $rows] = self::table($html, $heading, $number);
            $html = substr_replace($html, $draw($rows), $offset, 0);
        }

        return $html;
    }

    /**
     * One cabinet of each sub at about 1 m, from the table of the rendered page.
     *
     * @return array<string, array{color: string, points: list<array{float, float}>}> by the name in its head, points as [log10(Hz), dB]
     */
    public static function subLevels(string $html): array
    {
        [, $rows] = self::table($html, self::SUBS, 1);
        $levels = [];
        foreach (self::SUB_COLORS as $column => $color) {
            $levels[$rows[0][$column + 1]] = ['color' => $color, 'points' => self::overFrequency($rows, $column + 1)];
        }

        return $levels;
    }

    /**
     * Change of the RMS level in dB when every second sample gets a gain twice: the samples alternate between the
     * factor g and g².
     */
    public static function levelOfDoubledGain(float $db): float
    {
        $power = 10 ** ($db / 10);

        return 10 * log10(($power + $power ** 2) / 2);
    }

    /**
     * Level in dB of the mirror image that such a gain adds, against the tone.
     */
    public static function imageOfDoubledGain(float $db): float
    {
        $factor = 10 ** ($db / 20);

        return 20 * log10(abs(1 - $factor) / (1 + $factor));
    }

    /**
     * @param list<list<string>> $rows
     */
    private static function outputGain(array $rows): string
    {
        $deviations = static fn (int $column): array => array_map(
            static fn (array $point): array => [$point[0], $point[1] - $point[0]],
            self::points($rows, 0, $column),
        );
        $law = array_map(static fn (int $db): array => [(float) $db, self::levelOfDoubledGain($db) - $db], range(-40, 12));

        return self::figure(
            SessionCharts::linearPlot([
                new Line($law, size: SessionCharts::THIN, color: SessionCharts::MARK),
                self::dotted($deviations(1), HallCharts::SERIES[0]),
                self::dots($deviations(3), HallCharts::SERIES[2]),
            ], 'set gain in dB', -40, 15, 5, 'dB', height: SessionCharts::HEIGHT),
            [
                Sections::key(HallCharts::SERIES[0], 'compressor ratio 1:1.0'),
                Sections::key(SessionCharts::MARK, 'model of 1:1.0'),
                Sections::key(HallCharts::SERIES[2], '1:1.1 or Limit', 'dot'),
            ],
            'How far the output lies off the gain that was set. At 1:1.0 a boost comes out too loud and a cut too deep.',
        );
    }

    /**
     * @param list<list<string>> $rows
     */
    private static function outputCeiling(array $rows): string
    {
        return self::figure(
            SessionCharts::linearPlot(
                [self::dots(self::points($rows, 3, 4), HallCharts::SERIES[0])],
                'peak on IN5 in dBFS',
                -30,
                -8,
                2,
                'dB',
                min: 9,
                max: 14,
                height: SessionCharts::HEIGHT,
            ),
            [],
            'Crest factor of pink noise at seven combinations of gains. It drops once the output cuts the peaks.',
        );
    }

    /**
     * @param list<list<string>> $rows
     */
    private static function compressorImage(array $rows): string
    {
        $measured = self::points($rows, 3, 4);
        $law = array_map(
            static fn (float $db): array => [-self::levelOfDoubledGain($db), self::imageOfDoubledGain($db)],
            range(-13, -0.5, 0.25),
        );

        return self::figure(
            SessionCharts::linearPlot([
                new Line($law, size: SessionCharts::THIN, color: SessionCharts::MARK),
                self::dots($measured, HallCharts::SERIES[0]),
            ], 'depth in dB', 0, 16, 2, 'dB', height: SessionCharts::HEIGHT),
            [
                Sections::key(HallCharts::SERIES[0], 'measured', 'dot'),
                Sections::key(SessionCharts::MARK, 'model'),
            ],
            'Level of the mirror image against the tone. All nine runs lie on one curve, whatever their ratio, times and'
                .' frequency.',
        );
    }

    /**
     * @param list<list<string>> $rows
     */
    private static function imageInNoise(array $rows): string
    {
        $steps = static function (int $column) use ($rows): array {
            $points = [];
            foreach (\array_slice($rows, 1) as $row) {
                [$from, $to] = self::span($row[0]);
                $points[] = [log10($from * 1000), self::number($row[$column])];
                $points[] = [log10($to * 1000), self::number($row[$column])];
            }

            return $points;
        };

        return self::figure(
            SessionCharts::frequencyPlot([
                new Line($steps(1), size: SessionCharts::THICK, color: HallCharts::SERIES[0]),
                new Line($steps(2), size: SessionCharts::THICK, color: HallCharts::SERIES[1]),
            ], 'dB', min: 0, fromHz: 4000, toHz: 24000),
            [
                Sections::key(HallCharts::SERIES[0], $rows[0][1]),
                Sections::key(HallCharts::SERIES[1], $rows[0][2]),
            ],
            'What the image adds to pink noise per band. The deeper the limiter works, the lower the lift begins.',
        );
    }

    /**
     * @param list<list<string>> $rows
     */
    private static function limiterOnset(array $rows): string
    {
        return self::figure(
            SessionCharts::linearPlot([
                self::dotted(self::points($rows, 0, 1), HallCharts::SERIES[0]),
                self::dotted(self::points($rows, 0, 2), HallCharts::SERIES[1]),
                self::dots(self::points($rows, 0, 3), HallCharts::SERIES[2]),
            ], 'threshold in dB', -38, -22, 2, 'dB', max: 0, height: SessionCharts::HEIGHT),
            [
                Sections::key(HallCharts::SERIES[0], $rows[0][1]),
                Sections::key(HallCharts::SERIES[1], $rows[0][2]),
                Sections::key(HallCharts::SERIES[2], $rows[0][3], 'dot'),
            ],
            'Drop of the output meter while the threshold goes down. The dots of 5 kHz lie on the line of 1 kHz.',
        );
    }

    /**
     * @param list<list<string>> $rows
     */
    private static function subs(array $rows): string
    {
        return self::figure(
            SessionCharts::frequencyPlot(self::curves($rows, self::SUB_COLORS), 'dB', fromHz: 20, toHz: 2500),
            self::keys($rows, self::SUB_COLORS),
            'One cabinet of each type at about 1 m, each against its own mean from 40 to 125 Hz. Below about 300 Hz'
                .' the room is part of every curve.',
        );
    }

    /**
     * @param list<list<string>> $rows
     */
    private static function tecnare(array $rows): string
    {
        $colors = [self::WOOFER, self::HORN, self::TOP];

        return self::figure(
            SessionCharts::frequencyPlot(self::curves($rows, $colors), 'dBFS', fromHz: 100),
            self::keys($rows, $colors),
            'Both ways of the top alone and together, at about 1 m. The 8x8 split them for this test, so the crossover'
                .' is not the one of the rig.',
        );
    }

    /**
     * The table holds the levels after the rider has settled, so its way there is drawn as a dashed line.
     *
     * @param list<list<string>> $rows
     */
    private static function gainRider(array $rows): string
    {
        $before = $after = $gains = [];
        $last = null;
        foreach (\array_slice($rows, 1) as [$time, , $gain, $average, $status]) {
            [$from, $to] = self::span($time);
            $steady = $from + (1 === preg_match('/steady after (\d+) s/', $status, $match) ? (float) $match[1] : 0.0);
            $gain = self::number($gain);
            if (null !== $last) {
                $gains[] = new DashedLine([[$from, $last], [$steady, $gain]], size: SessionCharts::THIN, color: HallCharts::SERIES[3]);
            }
            $gains[] = new Line([[$steady, $gain], [$to, $gain]], size: SessionCharts::THICK, color: HallCharts::SERIES[3]);
            $last = $gain;
            if ('' === $average) {
                continue;
            }
            $average = self::number($average);
            $before[] = new Line([[$from, $average - $gain], [$to, $average - $gain]], size: SessionCharts::THICK, color: HallCharts::SERIES[6]);
            $after[] = new Line([[$steady, $average], [$to, $average]], size: SessionCharts::THICK, color: HallCharts::SERIES[2]);
        }

        return self::figure(
            [
                SessionCharts::linearPlot([...$before, ...$after], '', 0, 270, 30, 'dBFS'),
                SessionCharts::linearPlot($gains, 'time in s', 0, 270, 30, 'dB'),
            ],
            [
                Sections::key(HallCharts::SERIES[6], 'level before the rider, computed'),
                Sections::key(HallCharts::SERIES[2], 'level after the rider'),
                Sections::key(HallCharts::SERIES[3], 'gain of the rider'),
            ],
            'The level that comes in jumps, the level that goes out returns to its place. Between the steady values the'
                .' way of the gain is drawn straight and dashed.',
        );
    }

    /**
     * @param list<list<string>> $rows
     */
    private static function finalState(array $rows): string
    {
        [$lines, $keys] = self::takes($rows, FieldCurves::LEVELS, [HallCharts::SERIES[6], self::TOP, HallCharts::SERIES[3], SessionCharts::MARK]);

        return self::figure(
            SessionCharts::frequencyPlot($lines, 'dB'),
            $keys,
            'Third octaves at the centre mic, against the mean of all together from 200 Hz to 10 kHz. Subs and tops meet'
                .' near 130 Hz. From 40 to 125 Hz the level is about 10 dB higher than above.',
        );
    }

    /**
     * @param list<list<string>> $rows
     */
    private static function topDelay(array $rows): string
    {
        [$lines, $keys] = self::takes($rows, FieldCurves::DELAY, \array_slice(HallCharts::SERIES, 0, 3));

        return self::figure(
            SessionCharts::frequencyPlot($lines, 'dB', fromHz: 40, toHz: 200),
            $keys,
            'Change of the level through the 6.5 ms, 1/6-octave smoothed. One gap near 107 Hz fills up at every position,'
                .' below 60 Hz and above 150 Hz hardly anything changes.',
        );
    }

    /**
     * The takes in the second column of a table, with the names of the first.
     *
     * @param list<list<string>>                        $rows
     * @param array<int, list<array{int|float, float}>> $curves by the number of the take, points as [Hz, dB]
     * @param list<string>                              $colors
     *
     * @return array{list<Line>, list<array{color: string, label: string, kind: string}>} the lines and their legend
     */
    private static function takes(array $rows, array $curves, array $colors): array
    {
        $lines = $keys = [];
        foreach (\array_slice($rows, 1) as $i => [$name, $take]) {
            $curve = $curves[(int) $take] ?? throw new \UnexpectedValueException(\sprintf('There is no curve of take %s.', $take));
            $lines[] = self::dotted(array_map(static fn (array $point): array => [log10($point[0]), $point[1]], $curve), $colors[$i]);
            $keys[] = Sections::key($colors[$i], $name);
        }

        return [$lines, $keys];
    }

    /**
     * @param list<list<string>> $rows
     */
    private static function fanNoise(array $rows): string
    {
        $lines = $keys = [];
        foreach (\array_slice($rows, 1) as $i => $row) {
            $points = [];
            foreach (\array_slice($row, 2, preserve_keys: true) as $column => $cell) {
                $points[] = [log10(self::number($rows[0][$column])), self::number($cell)];
            }
            $lines[] = self::dotted($points, HallCharts::color($i));
            $keys[] = Sections::key(HallCharts::color($i), $row[0]);
        }

        return self::figure(
            SessionCharts::frequencyPlot($lines, 'dB', fromHz: 100),
            $keys,
            'Octave levels of the fans at the headset, by the duty they were held at.',
        );
    }

    /**
     * One line per column after the band, over the frequency.
     *
     * @param list<list<string>> $rows
     * @param list<string>       $colors
     *
     * @return list<Line>
     */
    private static function curves(array $rows, array $colors): array
    {
        return array_map(static fn (int $i, string $color): Line => self::dotted(self::overFrequency($rows, $i + 1), $color), array_keys($colors), $colors);
    }

    /**
     * One column over the band of the first.
     *
     * @param list<list<string>> $rows
     *
     * @return list<array{float, float}> points as [log10(Hz), value]
     */
    private static function overFrequency(array $rows, int $column): array
    {
        return array_map(static fn (array $point): array => [log10($point[0]), $point[1]], self::points($rows, 0, $column));
    }

    /**
     * The legend of curves(), named by the head of the table.
     *
     * @param list<list<string>> $rows
     * @param list<string>       $colors
     *
     * @return list<array{color: string, label: string, kind: string}>
     */
    private static function keys(array $rows, array $colors): array
    {
        return array_map(static fn (int $i, string $color): array => Sections::key($color, $rows[0][$i + 1]), array_keys($colors), $colors);
    }

    /**
     * Two columns as points, ascending, without the rows whose value is empty.
     *
     * @param list<list<string>> $rows
     *
     * @return list<array{float, float}>
     */
    private static function points(array $rows, int $x, int $y): array
    {
        $points = [];
        foreach (\array_slice($rows, 1) as $row) {
            if ('' !== $row[$y]) {
                $points[] = [self::number($row[$x]), self::number($row[$y])];
            }
        }
        sort($points);

        return $points;
    }

    /**
     * @param list<array{float, float}> $points
     */
    private static function dotted(array $points, string $color): Line
    {
        return new Line(self::marked($points, $color, SessionCharts::DOT), size: SessionCharts::THICK, color: $color);
    }

    /**
     * @param list<array{float, float}> $points
     */
    private static function dots(array $points, string $color): Line
    {
        return new Line(self::marked($points, $color, SessionCharts::DOT + 2), size: 0, color: $color);
    }

    /**
     * @param list<array{float, float}> $points
     *
     * @return list<Point>
     */
    private static function marked(array $points, string $color, int $size): array
    {
        return array_map(static fn (array $point): Point => new Point($point[0], $point[1], color: $color, size: $size), $points);
    }

    /**
     * @param Chart|list<Chart>                                       $charts
     * @param list<array{color: string, label: string, kind: string}> $keys
     */
    private static function figure(Chart|array $charts, array $keys, string $caption): string
    {
        $legend = implode('', array_map(static fn (array $key): string => \sprintf(
            '<li><span class="sw %s" style="--c:%s"></span>%s</li>',
            $key['kind'],
            $key['color'],
            htmlspecialchars($key['label']),
        ), $keys));

        return \sprintf(
            "<figure>\n%s%s\n<figcaption>%s</figcaption>\n</figure>\n",
            '' === $legend ? '' : '<ul class="legend">'.$legend."</ul>\n",
            $charts instanceof Chart ? $charts->render() : SessionCharts::stack(...$charts),
            htmlspecialchars($caption),
        );
    }

    /**
     * A table below a heading, before the next heading.
     *
     * @return array{int, list<list<string>>} where it starts in the page, and the text of its cells with the head first
     */
    private static function table(string $html, string $heading, int $number): array
    {
        $section = '~<h[2-6]\b[^>]* id="'.preg_quote($heading, '~').'".*?(?=<h[2-6]\b|\z)~s';
        if (1 !== preg_match($section, $html, $found, \PREG_OFFSET_CAPTURE)) {
            throw new \UnexpectedValueException(\sprintf('The page has no heading "%s".', $heading));
        }
        [$text, $start] = $found[0];
        preg_match_all('~<table>.*?</table>~s', $text, $tables, \PREG_OFFSET_CAPTURE);
        if (!isset($tables[0][$number - 1])) {
            throw new \UnexpectedValueException(\sprintf('There is no table %d below "%s".', $number, $heading));
        }
        [$table, $offset] = $tables[0][$number - 1];
        $rows = [];
        foreach (\Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$table)->querySelectorAll('tr') as $row) {
            $rows[] = array_map(static fn (\Dom\Element $cell): string => trim((string) $cell->textContent), [...$row->querySelectorAll('th, td')]);
        }

        return [$start + $offset, $rows];
    }

    /**
     * The first number of a cell, 1600 for "1.6 kHz".
     */
    private static function number(string $cell): float
    {
        if (1 !== preg_match('/[+-]?\d+(?:\.\d+)?/', str_replace('−', '-', $cell), $match)) {
            throw new \UnexpectedValueException(\sprintf('There is no number in "%s".', $cell));
        }

        return (float) $match[0] * (str_contains($cell, 'kHz') ? 1000 : 1);
    }

    /**
     * Both numbers of a cell such as "16 to 20 kHz".
     *
     * @return array{float, float}
     */
    private static function span(string $cell): array
    {
        if (1 !== preg_match('/^(\d+(?:\.\d+)?) to (\d+(?:\.\d+)?) /', $cell, $match)) {
            throw new \UnexpectedValueException(\sprintf('"%s" is no span.', $cell));
        }

        return [(float) $match[1], (float) $match[2]];
    }
}
