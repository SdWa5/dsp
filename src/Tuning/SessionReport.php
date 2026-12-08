<?php

namespace App\Tuning;

use App\Filter\Chain;
use Maantje\Charts\Annotations\XAxis\XAxisLineAnnotation;
use Maantje\Charts\Annotations\YAxis\YAxisLineAnnotation;
use Maantje\Charts\Chart;
use Maantje\Charts\Grid;
use Maantje\Charts\Line\Line;
use Maantje\Charts\Line\Lines;
use Maantje\Charts\Line\Point;
use Maantje\Charts\XAxis;
use Maantje\Charts\YAxis;

/**
 * The plots of the home session report: repeatability, a planted cut, arrivals, the align solution per take and
 * the coherence of the two capture channels, from the take fixtures of one or more session directories.
 *
 * Each section is a chart as SVG with a caption naming its pass mark, or null with a note when its takes are
 * missing. The numbers stay in docs/measurements.md; this only draws them. Frequency axes are log10(Hz), because
 * the chart library has no log axis.
 */
final class SessionReport
{
    public const FROM_HZ = 1000.0;
    public const TO_HZ = 8000.0;
    /** Frequency axis of every plot; outside FROM_HZ to TO_HZ the lines fade, since the pass marks skip it */
    public const PLOT_FROM_HZ = 20.0;
    public const PLOT_TO_HZ = 20000.0;
    /** The mic-channels gate reads the bands from 1 to 4 kHz */
    public const GATE_TO_HZ = 4000.0;
    /** Takes of two crossover ways whose shots 0 and 1 go to Align: session A's c1-xo-*, session B's align runs */
    public const ALIGN_TAKES = '/^c1-xo-|-align-/';
    /** A repeated align must land within this many samples of the first, as in step 6 */
    public const ALIGN_TOLERANCE = 2.0;

    private const WIDTH = 860;
    private const HEIGHT = 360;
    private const OUT1 = '#2a78b8';
    private const OUT2 = '#d9822b';
    private const MARK = '#7a7a7a';
    private const GRID_LINES = 6;
    /** Hex alpha appended to a colour for the parts outside the evaluated band */
    private const FADED = '40';

    /** @var array<string, array<string, mixed>> raw take JSON by name, in directory and name order */
    private array $takes = [];
    private ?float $geometryOffset = null;
    /** @var array<string, list<array{hz: float, coherence: float}>>|null */
    private ?array $micChannels = null;

    /**
     * @param list<string> $dirs fixture directories with take JSON, geometry.json and mic-channels.json
     */
    public function __construct(array $dirs)
    {
        foreach ($dirs as $dir) {
            $found = 0;
            foreach (glob(rtrim($dir, '/').'/*.json') ?: [] as $path) {
                $name = basename($path, '.json');
                $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
                if ('geometry' === $name) {
                    $this->geometryOffset ??= self::offset(RigGeometry::fromFile($path));
                } elseif ('mic-channels' === $name) {
                    $this->micChannels ??= $data;
                } elseif (\is_array($data) && isset($data['shots'])) {
                    $this->takes[$name] = $data;
                    ++$found;
                }
            }
            if (0 === $found) {
                throw new \InvalidArgumentException(\sprintf('No take JSON in %s', $dir));
            }
        }
    }

    /**
     * @return list<array{id: string, title: string, caption: string, svg: string|null, note: string|null, list: list<string>}>
     */
    public function sections(): array
    {
        return [
            $this->repeatability(),
            $this->cut(),
            $this->arrivals(),
            $this->align(),
            $this->micChannels(),
        ];
    }

    /**
     * @return array{id: string, title: string, caption: string, svg: string|null, note: string|null, list: list<string>}
     */
    private function repeatability(): array
    {
        $names = $this->named('/^a2-full-\d+$/');
        $section = self::section('repeatability', 'A2 repeatability', '1/12-octave smoothed |H| of Out1 (blue) and Out2 (orange) over the five full takes. Only 1 to 8 kHz (between the dashed lines) is evaluated; the headset mic is deaf below ca. 200 Hz, so the faded parts are no evidence. Pass: every third-octave band from 1 to 8 kHz within 0.5 dB.');
        if ([] === $names) {
            return [...$section, 'note' => 'No a2-full-* takes in these directories.'];
        }
        $lines = [];
        foreach ($names as $name) {
            foreach ([0 => self::OUT1, 1 => self::OUT2] as $k => $color) {
                $points = self::smoothed($this->takes[$name]['shots'][$k], from: self::PLOT_FROM_HZ, to: self::PLOT_TO_HZ);
                array_push($lines, ...self::faded($points, $color, 1, self::FROM_HZ, self::TO_HZ));
            }
        }

        return [...$section, 'svg' => self::frequencyChart($lines, 'dB', self::bandMarks(self::FROM_HZ, self::TO_HZ))];
    }

    /**
     * Measured minus predicted as in HomeBoseTest::testA3CutMatchesThePrediction.
     *
     * @return array{id: string, title: string, caption: string, svg: string|null, note: string|null, list: list<string>}
     */
    private function cut(): array
    {
        $section = self::section('cut', 'A3 planted cut', 'Measured change of Out1, 1/12-octave smoothed (blue), against the change Chain::output predicts (black), ±1 dB around it in grey where evaluated (1 to 8 kHz, between the outer dashed lines; faded outside); the planted peak sits at 2520 Hz. Pass: every third-octave band from 1 to 8 kHz within 1 dB.');
        if (!isset($this->takes['a3-cut'], $this->takes['a2-full-1'])) {
            return [...$section, 'note' => 'Needs the takes a3-cut and a2-full-1.'];
        }
        $cutTake = $this->takes['a3-cut'];
        $baseTake = $this->takes['a2-full-1'];
        $predictedCut = Chain::output($cutTake['settings']['out1']);
        $predictedBase = Chain::output($baseTake['settings']['out1']);
        $cutPoints = self::smoothed($cutTake['shots'][0], from: self::PLOT_FROM_HZ, to: self::PLOT_TO_HZ);
        $basePoints = self::smoothed($baseTake['shots'][0], from: self::PLOT_FROM_HZ, to: self::PLOT_TO_HZ);
        $measured = $predicted = $upper = $lower = [];
        if (array_column($cutPoints, 0) === array_column($basePoints, 0)) {
            foreach ($cutPoints as $i => [$x, $db]) {
                $measured[] = [$x, $db - $basePoints[$i][1]];
            }
        } else {
            $base = array_column(self::bands($baseTake['shots'][0]), 'db', 'label');
            foreach (self::bands($cutTake['shots'][0]) as $band) {
                $measured[] = [log10($band['hz']), $band['db'] - $base[$band['label']]];
            }
        }
        foreach ($measured as [$x]) {
            $hz = 10 ** $x;
            $change = $predictedCut->db($hz) - $predictedBase->db($hz);
            $predicted[] = [$x, $change];
            if ($hz >= self::FROM_HZ * 0.99 && $hz <= self::TO_HZ * 1.01) {
                $upper[] = [$x, $change + 1.0];
                $lower[] = [$x, $change - 1.0];
            }
        }

        return [...$section, 'svg' => self::frequencyChart([
            new Line($upper, size: 1, color: self::MARK),
            new Line($lower, size: 1, color: self::MARK),
            new Line($predicted, size: 2, color: 'currentColor'),
            ...self::faded($measured, self::OUT1, 3, self::FROM_HZ, self::TO_HZ),
        ], 'dB', [
            ...self::bandMarks(self::FROM_HZ, self::TO_HZ),
            new XAxisLineAnnotation(x: log10(2520.0), color: self::MARK, size: 1, dash: '4 4', labelBackgroundColor: 'none'),
        ])];
    }

    /**
     * @return array{id: string, title: string, caption: string, svg: string|null, note: string|null, list: list<string>}
     */
    private function arrivals(): array
    {
        $section = self::section('arrivals', 'Arrivals', \sprintf(
            'Out2 minus Out1 per take in samples, by first arrival (onset, blue) and by strongest peak (orange)%s. Since 1.6.0 align searches around the onsets. Crossover takes (c1-xo) add the group delay of the 2520 Hz filters.',
            null === $this->geometryOffset ? '' : \sprintf('; the dashed line is the geometry, %+.0f samples', $this->geometryOffset),
        ));
        $names = $onsets = $peaks = $missing = [];
        foreach ($this->takes as $name => $take) {
            if (!self::twoWays($take)) {
                continue;
            }
            [$a, $b] = [$take['shots'][0]['transfer'], $take['shots'][1]['transfer']];
            if (!isset($a['onset'], $b['onset'])) {
                if (preg_match(self::ALIGN_TAKES, $name) || str_starts_with($name, 'a2-full-')) {
                    $missing[] = $name;
                }
                continue;
            }
            $x = \count($names);
            $names[] = $name;
            $onsets[] = new Point($x, $b['onset'] - $a['onset'], self::OUT1, 6);
            if (isset($a['delay'], $b['delay'])) {
                $peaks[] = new Point($x, $b['delay'] - $a['delay'], self::OUT2, 6);
            }
        }
        if ([] === $names) {
            return [...$section, 'note' => 'No take with an onset on both ways.'];
        }
        $annotations = null === $this->geometryOffset ? [] : [new YAxisLineAnnotation(y: $this->geometryOffset, color: self::MARK, size: 1, dash: '4 4', labelBackgroundColor: 'none')];

        return [
            ...$section,
            'svg' => self::takeChart($names, [$onsets, $peaks], 'samples', $annotations),
            'list' => array_map(static fn (string $n): string => "$n: no clear arrival on a way", $missing),
        ];
    }

    /**
     * @return array{id: string, title: string, caption: string, svg: string|null, note: string|null, list: list<string>}
     */
    private function align(): array
    {
        $section = self::section('align', 'Align per take', \sprintf(
            'What align would do for each crossover take with nothing planted: shift Out2 by S samples (y) so both ways add up best at the crossover, blue keeping its polarity, orange also inverting it. The takes repeat one setup, so a mic that can judge alignment gives the same dot every time; dashed: the first answer ± %.0f samples. Inverting and shifting half a period (ca. 10 samples at 2.5 kHz) sound nearly the same, so two dots that far apart in different colours are one answer the mic cannot tell apart.',
            self::ALIGN_TOLERANCE,
        ));
        $names = $points = $refused = [];
        $first = null;
        foreach ($this->named(self::ALIGN_TAKES) as $name) {
            $set = TakeSet::fromArray($this->takes[$name]);
            try {
                $solution = Align::solveTransfers($set->transfers[0], $set->transfers[1]);
            } catch (\RuntimeException $e) {
                $refused[] = "$name: ".$e->getMessage();
                continue;
            }
            if (null === $solution) {
                $refused[] = "$name: no clear arrival";
                continue;
            }
            $first ??= $solution['delay'];
            $points[] = new Point(\count($names), $solution['delay'], $solution['invert'] ? self::OUT2 : self::OUT1, 6);
            $names[] = $name;
        }
        if ([] === $names) {
            return [...$section, 'note' => 'No align take with an onset on both ways.', 'list' => $refused];
        }
        $band = [];
        foreach ([-1, 1] as $side) {
            $band[] = new YAxisLineAnnotation(y: $first + $side * self::ALIGN_TOLERANCE, color: self::MARK, size: 1, dash: '4 4', labelBackgroundColor: 'none');
        }

        return [...$section, 'svg' => self::takeChart($names, [$points], 'samples', $band), 'list' => $refused];
    }

    /**
     * @return array{id: string, title: string, caption: string, svg: string|null, note: string|null, list: list<string>}
     */
    private function micChannels(): array
    {
        $section = self::section('mic-channels', 'Mic channels', 'Coherence γ² between the two capture channels per third octave: the headset as used in the takes (a2-full-2, blue) and the notebook mic (orange). Near 1 in every band means one capsule on both channels; falling with frequency means two capsules a few cm apart. The gate reads 1 to 4 kHz (between the dashed lines); faded outside.');
        if (null === $this->micChannels) {
            return [...$section, 'note' => 'No mic-channels.json in these directories.'];
        }
        $lines = [];
        foreach (['headset' => self::OUT1, 'internal' => self::OUT2] as $source => $color) {
            $points = [];
            foreach ($this->micChannels[$source] ?? [] as $band) {
                if ($band['hz'] >= self::PLOT_FROM_HZ * 0.99 && $band['hz'] <= self::PLOT_TO_HZ * 1.01) {
                    $points[] = [log10($band['hz']), $band['coherence']];
                }
            }
            array_push($lines, ...self::faded($points, $color, 2, self::FROM_HZ, self::GATE_TO_HZ, 6.0));
        }

        return [...$section, 'svg' => self::frequencyChart($lines, 'γ²', self::bandMarks(self::FROM_HZ, self::GATE_TO_HZ), 0.0, 1.0)];
    }

    /**
     * @return array{id: string, title: string, caption: string, svg: string|null, note: string|null, list: list<string>}
     */
    private static function section(string $id, string $title, string $caption): array
    {
        return ['id' => $id, 'title' => $title, 'caption' => $caption, 'svg' => null, 'note' => null, 'list' => []];
    }

    /**
     * @return list<string> take names matching $pattern, in directory and name order
     */
    private function named(string $pattern): array
    {
        return array_values(array_filter(array_keys($this->takes), static fn (string $n): bool => 1 === preg_match($pattern, $n)));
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
     * The geometry's Out2 minus Out1 in samples, null when the rig has no such reading yet.
     */
    private static function offset(RigGeometry $geometry): ?float
    {
        foreach ($geometry->derived() as $row) {
            if ('Out1 arrives later than Out2' === $row['name']) {
                return -$row['value'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $shot
     *
     * @return list<array{hz: float, label: string, db: float}>
     */
    private static function bands(array $shot): array
    {
        return array_values(array_filter(
            $shot['transfer']['bands'],
            static fn (array $band): bool => $band['hz'] >= self::FROM_HZ * 0.99 && $band['hz'] <= self::TO_HZ * 1.01,
        ));
    }

    /**
     * The shot's |H| from $from to $to Hz, power-averaged over 1/$perOctave octave around each analysis point.
     *
     * Each point averages 10^(dB/10) of every point within half the smoothing width of it, so on the 1/48-octave
     * grid of Transfer::points() 1/12 octave spans two points to either side. A shot without points falls back to
     * its third-octave bands from FROM_HZ to TO_HZ.
     *
     * @param array<string, mixed> $shot take shot with points [Hz, dB, phase°, γ²] and transfer bands
     *
     * @return list<array{float, float}> points as [log10(Hz), dB]
     */
    public static function smoothed(array $shot, int $perOctave = 12, float $from = self::FROM_HZ, float $to = self::TO_HZ): array
    {
        if (!isset($shot['points']) || [] === $shot['points']) {
            return self::bandPoints($shot);
        }
        $half = 1 / (2 * $perOctave) + 1e-9;
        $all = array_map(static fn (array $p): array => [log((float) $p[0], 2), (float) $p[1]], $shot['points']);
        $smoothed = [];
        foreach ($shot['points'] as $point) {
            $hz = (float) $point[0];
            if ($hz < $from * 0.99 || $hz > $to * 1.01) {
                continue;
            }
            $centre = log($hz, 2);
            $sum = 0.0;
            $count = 0;
            foreach ($all as [$octave, $db]) {
                if (abs($octave - $centre) <= $half) {
                    $sum += 10 ** ($db / 10);
                    ++$count;
                }
            }
            $smoothed[] = [log10($hz), 10 * log10($sum / $count)];
        }

        return $smoothed;
    }

    /**
     * One line split at $from and $to Hz: full colour inside, faded outside, the parts sharing their edge points.
     *
     * @param list<array{float, float}> $points as [log10(Hz), value], ascending
     *
     * @return list<Line>
     */
    private static function faded(array $points, string $color, int $size, float $from, float $to, ?float $curve = null): array
    {
        [$low, $high] = [log10($from) - 1e-9, log10($to) + 1e-9];
        $below = array_values(array_filter($points, static fn (array $p): bool => $p[0] < $low));
        $inside = array_values(array_filter($points, static fn (array $p): bool => $p[0] >= $low && $p[0] <= $high));
        $above = array_values(array_filter($points, static fn (array $p): bool => $p[0] > $high));
        if ([] !== $inside) {
            if ([] !== $below) {
                $below[] = $inside[0];
            }
            if ([] !== $above) {
                array_unshift($above, $inside[\count($inside) - 1]);
            }
        }
        $lines = [];
        foreach ([[$below, $color.self::FADED], [$inside, $color], [$above, $color.self::FADED]] as [$part, $partColor]) {
            if (\count($part) > 1) {
                $lines[] = new Line($part, size: $size, color: $partColor, curve: $curve);
            }
        }

        return $lines;
    }

    /**
     * Dashed vertical lines at both edges of the evaluated band.
     *
     * @return list<XAxisLineAnnotation>
     */
    private static function bandMarks(float $from, float $to): array
    {
        return array_map(
            static fn (float $hz): XAxisLineAnnotation => new XAxisLineAnnotation(x: log10($hz), color: self::MARK, size: 1, dash: '6 3', labelBackgroundColor: 'none'),
            [$from, $to],
        );
    }

    /**
     * @param array<string, mixed> $shot
     *
     * @return list<array{float, float}>
     */
    private static function bandPoints(array $shot): array
    {
        return array_map(static fn (array $band): array => [log10($band['hz']), (float) $band['db']], self::bands($shot));
    }

    /**
     * @param list<Line>                $lines       points as [log10(Hz), value]
     * @param list<XAxisLineAnnotation> $annotations
     */
    private static function frequencyChart(array $lines, string $unit, array $annotations = [], ?float $min = null, ?float $max = null): string
    {
        [$from, $to] = [log10(self::PLOT_FROM_HZ), log10(self::PLOT_TO_HZ)];
        $values = array_merge(...array_map(static fn (Line $l): array => $l->yPoints(), $lines));
        if ([] === $values) {
            $values = [0.0];
        }
        $steps = 5;
        if (null === $min || null === $max) {
            [$min, $max, $steps] = self::niceRange(min($values) - 0.2, max($values) + 0.2);
        }
        $ticks = array_values(array_filter(
            array_map('log10', [20, 50, 100, 200, 500, 1000, 2000, 4000, 8000, 16000]),
            static fn (float $x): bool => $x >= $from - 1e-9 && $x <= $to + 1e-9,
        ));

        return self::render(
            new XAxis(data: $ticks, title: 'Hz', minValue: $from, maxValue: $to, annotations: $annotations, formatter: fn (float $x): string => SessionReport::hz($x)),
            new YAxis(title: $unit, minValue: $min, maxValue: $max, characterSize: 8, formatter: fn (float $v): string => SessionReport::number($v)),
            [new Lines($lines)],
            $steps,
        );
    }

    /**
     * @param list<string>              $names       one x position per take
     * @param list<list<Point>>         $series      dots, drawn without a line
     * @param list<YAxisLineAnnotation> $annotations
     */
    private static function takeChart(array $names, array $series, string $unit, array $annotations): string
    {
        $values = array_merge(...array_map(static fn (array $points): array => array_map(static fn (Point $p): float => $p->y, $points), $series));
        $values = array_merge($values, array_map(static fn (YAxisLineAnnotation $a): float => $a->y, $annotations));
        if ([] === $values) {
            $values = [0.0];
        }
        [$low, $high, $steps] = self::niceRange(min($values) - 2, max($values) + 2);
        $label = function (float $x) use ($names): string {
            return $names[(int) round($x)] ?? '';
        };

        return self::render(
            new XAxis(data: array_map('floatval', array_keys($names)), title: 'take', minValue: -0.5, maxValue: \count($names) - 0.5, formatter: $label, fontSize: 11),
            new YAxis(title: $unit, minValue: $low, maxValue: $high, characterSize: 8, annotations: $annotations, formatter: fn (float $v): string => SessionReport::number($v)),
            [new Lines(array_map(static fn (array $points): Line => new Line($points, size: 0), array_filter($series)))],
            $steps,
        );
    }

    /**
     * @param list<Lines> $series
     * @param int         $steps  grid lines, which are also the y labels
     */
    private static function render(XAxis $x, YAxis $y, array $series, int $steps): string
    {
        return (new Chart(
            width: self::WIDTH,
            height: self::HEIGHT,
            background: null,
            color: 'currentColor',
            fontSize: 13,
            fontFamily: 'Inter, sans-serif',
            grid: new Grid(lines: $steps),
            yAxis: $y,
            xAxis: $x,
            series: $series,
            bottomMargin: 55,
        ))->render();
    }

    /**
     * The range around $low to $high in steps of 1, 2 or 5 times a power of ten, about GRID_LINES of them.
     *
     * @return array{float, float, int} from, to, number of steps
     */
    private static function niceRange(float $low, float $high): array
    {
        $raw = max(1e-9, ($high - $low) / self::GRID_LINES);
        $power = 10 ** floor(log10($raw));
        $step = 10 * $power;
        foreach ([1, 2, 5] as $factor) {
            if ($factor * $power >= $raw) {
                $step = $factor * $power;
                break;
            }
        }
        $from = floor($low / $step) * $step;
        $to = ceil($high / $step) * $step;

        return [$from, $to, max(1, (int) round(($to - $from) / $step))];
    }

    /**
     * Axis label of log10(Hz); public because the chart library calls formatters bound to its axis.
     */
    public static function hz(float $x): string
    {
        $hz = 10 ** $x;

        return $hz >= 1000 ? round($hz / 1000).'k' : (string) round($hz);
    }

    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}
