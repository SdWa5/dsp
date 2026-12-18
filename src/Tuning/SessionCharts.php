<?php

namespace App\Tuning;

use Maantje\Charts\Annotations\XAxis\XAxisLineAnnotation;
use Maantje\Charts\Annotations\YAxis\YAxisLineAnnotation;
use Maantje\Charts\Chart;
use Maantje\Charts\Grid;
use Maantje\Charts\Line\Line;
use Maantje\Charts\Line\Lines;
use Maantje\Charts\Line\Point;
use Maantje\Charts\Serie;
use Maantje\Charts\XAxis;
use Maantje\Charts\YAxis;

/** Shared SVG charts and axis layout for the home session report. */
final class SessionCharts
{
    public const WIDTH = 860;
    public const HEIGHT = 360;
    public const SMALL_HEIGHT = 220;
    /** Radius of every dot series in px */
    public const DOT = 3;
    /** Stroke of a main line in px; browsers keep it at this width at any scale (docs.css) */
    public const THICK = 2;
    /** Stroke of a reference or theory line in px */
    public const THIN = 1;
    public const OUT1 = '#2a78b8';
    public const OUT2 = '#d9822b';
    /** Hex alpha of a band's fill inside and outside the evaluated range */
    public const BAND_FILL = '4d';
    public const BAND_FILL_FADED = '1a';
    public const MARK = '#7a7a7a';
    public const GRID_LINES = 6;
    /** Frequency ticks of a chart that spans at most a decade, such as a zoom chart */
    private const ZOOM_TICKS = [20, 25, 30, 40, 50, 60, 80, 100, 125, 150, 200, 250, 300, 400, 500, 600, 800, 1000, 1500, 2000, 2500, 3000, 4000, 5000, 6000, 8000, 10000, 15000, 20000];
    private const BOTTOM_MARGIN = 55;
    /** Hex alpha appended to a colour for the parts outside the evaluated range */
    public const FADED = '40';

    /**
     * A band split at $from and $to Hz: filled and outlined inside, faintly outside.
     *
     * @param list<array{float, float, float}> $points [log10(Hz), low, high], ascending
     * @param string                           $color  #rrggbb
     *
     * @return list<Band>
     */
    public static function fadedBand(array $points, string $color, float $from, float $to): array
    {
        [$below, $inside, $above] = self::split($points, $from, $to);
        $bands = [];
        foreach ([[$below, false], [$inside, true], [$above, false]] as [$part, $evaluated]) {
            if (\count($part) > 1) {
                $bands[] = new Band($part, $color.($evaluated ? self::BAND_FILL : self::BAND_FILL_FADED), $color.self::FADED);
            }
        }

        return $bands;
    }

    /**
     * Points below $from, from $from to $to, and above $to Hz; the outer parts share their edge point with the
     * middle so the drawing has no gap.
     *
     * @template T of array{0: float}
     *
     * @param list<T> $points first element log10(Hz), ascending
     *
     * @return array{list<T>, list<T>, list<T>}
     */
    public static function split(array $points, float $from, float $to): array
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

        return [$below, $inside, $above];
    }

    /**
     * Dashed vertical lines at both edges of the evaluated range.
     *
     * @return list<XAxisLineAnnotation>
     */
    public static function rangeMarks(float $from, float $to): array
    {
        return array_map(
            static fn (float $hz): XAxisLineAnnotation => new XAxisLineAnnotation(x: log10($hz), color: self::MARK, size: 1, dash: '6 3', labelBackgroundColor: 'none'),
            [$from, $to],
        );
    }

    /**
     * A frequency chart, unrendered, so its plot edges can be read after render().
     *
     * @param list<Line>                $lines        points as [log10(Hz), value]
     * @param list<XAxisLineAnnotation> $annotations
     * @param list<YAxisLineAnnotation> $yAnnotations
     * @param list<Band>                $bands        drawn under the lines
     */
    public static function frequencyPlot(array $lines, string $unit, array $annotations = [], ?float $min = null, ?float $max = null, array $yAnnotations = [], int $height = self::HEIGHT, array $bands = [], float $fromHz = SessionReport::PLOT_FROM_HZ, float $toHz = SessionReport::PLOT_TO_HZ): Chart
    {
        [$from, $to] = [log10($fromHz), log10($toHz)];
        $values = array_merge(...array_map(static fn (Line $l): array => $l->yPoints(), $lines));
        foreach ($bands as $band) {
            array_push($values, $band->minValue(), $band->maxValue());
        }
        if ([] === $values) {
            $values = [0.0];
        }
        // A nice step (1, 2 or 5 × 10^n) also for a given range, so 0 gets a grid line whenever the range spans it.
        [$min, $max, $steps] = self::niceRange($min ?? min($values) - 0.2, $max ?? max($values) + 0.2);
        $ticks = array_values(array_filter(
            array_map('log10', $toHz / $fromHz > 10 ? [20, 50, 100, 200, 500, 1000, 2000, 5000, 10000, 20000] : self::ZOOM_TICKS),
            static fn (float $x): bool => $x >= $from - 1e-9 && $x <= $to + 1e-9,
        ));

        return self::chart(
            new XAxis(data: $ticks, title: 'Hz', minValue: $from, maxValue: $to, annotations: $annotations, formatter: fn (float $x): string => SessionReport::hz($x)),
            new YAxis(title: $unit, minValue: $min, maxValue: $max, characterSize: 8, labelMargin: self::labelMargin($min, $max, $steps), annotations: $yAnnotations, formatter: fn (float $v): string => SessionReport::number($v)),
            [...$bands, new Lines($lines)],
            $steps,
            $height,
        );
    }

    /**
     * A chart over a linear x axis such as time or delay, unrendered, ticks every $step from $from to $to.
     *
     * @param list<Line>                $lines        points as [x, value]
     * @param list<XAxisLineAnnotation> $annotations
     * @param list<YAxisLineAnnotation> $yAnnotations
     */
    public static function linearPlot(array $lines, string $xTitle, float $from, float $to, float $step, string $unit, array $annotations = [], ?float $min = null, ?float $max = null, array $yAnnotations = [], int $height = self::SMALL_HEIGHT): Chart
    {
        $values = array_merge(...array_map(static fn (Line $l): array => $l->yPoints(), $lines));
        if ([] === $values) {
            $values = [0.0];
        }
        [$min, $max, $steps] = self::niceRange($min ?? min($values) - 0.1, $max ?? max($values) + 0.1);
        $ticks = array_map(static fn (int $i): float => $from + $i * $step, range(0, (int) round(($to - $from) / $step)));

        return self::chart(
            new XAxis(data: $ticks, title: $xTitle, minValue: $from, maxValue: $to, annotations: $annotations, formatter: fn (float $x): string => SessionReport::number($x)),
            new YAxis(title: $unit, minValue: $min, maxValue: $max, characterSize: 8, labelMargin: self::labelMargin($min, $max, $steps), annotations: $yAnnotations, formatter: fn (float $v): string => SessionReport::number($v)),
            [new Lines($lines)],
            $steps,
            $height,
        );
    }

    /**
     * $upper with a zoom chart of its evaluated range FROM_HZ to TO_HZ under it, as high as $upper, the y range fitted
     * to what is drawn there, in one SVG. Two dashed zoom lines run from FROM_HZ and TO_HZ on the lower edge of the upper plot to the
     * upper corners of the lower plot.
     *
     * @param list<Line>                $lines        points as [log10(Hz), value], inside the band
     * @param list<Band>                $bands
     * @param list<XAxisLineAnnotation> $annotations
     * @param list<YAxisLineAnnotation> $yAnnotations horizontal limits, as in the upper chart
     */
    public static function zoomChart(Chart $upper, array $lines, array $bands, array $annotations = [], string $unit = 'dB', float $fromHz = SessionReport::FROM_HZ, float $toHz = SessionReport::TO_HZ, ?float $min = null, ?float $max = null, array $yAnnotations = []): string
    {
        $clipped = [];
        foreach ($bands as $band) {
            [, $inside] = self::split($band->points, $fromHz, $toHz);
            if (\count($inside) > 1) {
                $clipped[] = new Band($inside, $band->fill, $band->stroke, $band->size);
            }
        }
        // Clipped by x alone, so Point dots keep their color and size.
        $low = log10($fromHz) - 1e-9;
        $high = log10($toHz) + 1e-9;
        $inRange = static function (Point|array $point) use ($low, $high): bool {
            $x = \is_array($point) ? $point[0] : $point->x;

            return $x >= $low && $x <= $high;
        };
        $kept = [];
        foreach ($lines as $line) {
            $points = array_values(array_filter($line->points, $inRange));
            if ([] !== $points) {
                $kept[] = new Line($points, size: $line->size, color: $line->color, curve: $line->curve);
            }
        }
        // Margins are final only after render(), which widens the left one for the y labels.
        $upperSvg = $upper->render();
        // The upper chart's own height, whatever height frequencyPlot() built it with; the zoom gets the same.
        $offset = (int) round($upper->bottom()) + self::BOTTOM_MARGIN;
        $lower = self::frequencyPlot($kept, $unit, $annotations, $min, $max, height: $offset, yAnnotations: $yAnnotations, bands: $clipped, fromHz: $fromHz, toHz: $toHz);
        $lowerSvg = $lower->render();
        $links = '';
        foreach ([[$fromHz, $lower->left()], [$toHz, $lower->right()]] as [$hz, $to]) {
            $links .= \sprintf(
                '<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1" stroke-dasharray="4 4"/>',
                $upper->xFor(log10($hz)),
                $upper->bottom(),
                $to,
                $offset + $lower->top(),
                self::MARK,
            );
        }

        return \sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%2$d" height="%3$d" viewBox="0 0 %2$d %3$d">%1$s<g transform="translate(0 %4$d)">%5$s</g>%6$s</svg>',
            self::inner($upperSvg),
            self::WIDTH,
            2 * $offset,
            $offset,
            self::inner($lowerSvg),
            $links,
        );
    }

    /**
     * Charts one under the other in one SVG, each as high as it was built.
     */
    public static function stack(Chart ...$charts): string
    {
        $inner = '';
        $offset = 0;
        foreach ($charts as $chart) {
            // Margins are final only after render().
            $svg = $chart->render();
            $inner .= \sprintf('<g transform="translate(0 %d)">%s</g>', $offset, self::inner($svg));
            $offset += (int) round($chart->bottom()) + self::BOTTOM_MARGIN;
        }

        return \sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%2$d" height="%3$d" viewBox="0 0 %2$d %3$d">%1$s</svg>', $inner, self::WIDTH, $offset);
    }

    /**
     * Rendered SVGs one under the other in one SVG, each as high as its root element says, such as a zoomChart()
     * with a coherence chart under it.
     */
    public static function stackSvg(string ...$svgs): string
    {
        $inner = '';
        $offset = 0;
        foreach ($svgs as $svg) {
            if (1 !== preg_match('/^\s*<svg\b[^>]*\bheight="(\d+(?:\.\d+)?)"/', $svg, $m)) {
                throw new \InvalidArgumentException('An SVG to stack needs a height on its root element.');
            }
            $inner .= \sprintf('<g transform="translate(0 %d)">%s</g>', $offset, self::inner($svg));
            $offset += (int) round((float) $m[1]);
        }

        return \sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%2$d" height="%3$d" viewBox="0 0 %2$d %3$d">%1$s</svg>', $inner, self::WIDTH, $offset);
    }

    /**
     * The content of a rendered chart without its root svg element, to nest it without the page's svg rules.
     */
    private static function inner(string $svg): string
    {
        return (string) preg_replace(['/^\s*<svg\b[^>]*>/', '/<\/svg>\s*$/'], '', $svg);
    }

    /**
     * @param list<string>      $names  one x position per take
     * @param list<list<Point>> $series dots, drawn without a line
     * @param list<Band>        $bands  drawn under the dots and kept inside the y range
     */
    public static function takeChart(array $names, array $series, string $unit, array $bands = []): string
    {
        $values = array_merge(...array_map(static fn (array $points): array => array_map(static fn (Point $p): float => $p->y, $points), $series));
        foreach ($bands as $band) {
            array_push($values, $band->minValue(), $band->maxValue());
        }
        if ([] === $values) {
            $values = [0.0];
        }
        [$low, $high, $steps] = self::niceRange(min($values) - 2, max($values) + 2);
        $label = function (float $x) use ($names): string {
            return $names[(int) round($x)] ?? '';
        };

        return self::render(
            new XAxis(data: array_map('floatval', array_keys($names)), title: 'take', minValue: -0.5, maxValue: \count($names) - 0.5, formatter: $label, fontSize: 11),
            new YAxis(title: $unit, minValue: $low, maxValue: $high, characterSize: 8, labelMargin: self::labelMargin($low, $high, $steps), formatter: fn (float $v): string => SessionReport::number($v)),
            [...$bands, new Lines(array_map(static fn (array $points): Line => new Line($points, size: 0), array_filter($series)))],
            $steps,
        );
    }

    /**
     * @param list<Serie> $series
     * @param int         $steps  grid lines, which are also the y labels
     */
    private static function render(XAxis $x, YAxis $y, array $series, int $steps, int $height = self::HEIGHT): string
    {
        return self::chart($x, $y, $series, $steps, $height)->render();
    }

    /**
     * @param list<Serie> $series
     */
    private static function chart(XAxis $x, YAxis $y, array $series, int $steps, int $height = self::HEIGHT): Chart
    {
        return new Chart(
            width: self::WIDTH,
            height: $height,
            background: null,
            color: 'currentColor',
            fontSize: 13,
            fontFamily: 'Inter, sans-serif',
            grid: new Grid(lines: $steps),
            yAxis: $y,
            xAxis: $x,
            series: $series,
            bottomMargin: self::BOTTOM_MARGIN,
        );
    }

    /**
     * The range around $low to $high in steps of 1, 2 or 5 times a power of ten, about GRID_LINES of them.
     *
     * @return array{float, float, int} from, to, number of steps
     */
    public static function niceRange(float $low, float $high): array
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
     * Extra left margin for the widest y label. maantje/charts sizes the margin from the label of the maximum
     * only, so on a 0 to 1 axis the title "γ²" lands on the label "0.6".
     */
    private static function labelMargin(float $min, float $max, int $steps): int
    {
        $widths = array_map(static fn (int $i): int => \strlen(SessionReport::number($min + ($max - $min) * $i / max(1, $steps))), range(0, max(1, $steps)));

        return (max($widths) - \strlen(SessionReport::number($max))) * 8;
    }
}
