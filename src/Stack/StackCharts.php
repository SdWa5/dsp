<?php

declare(strict_types=1);

namespace App\Stack;

use App\Model\Device;
use App\Tuning\Report\Hall\HallCharts;
use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;
use App\Tuning\SessionReport;
use Maantje\Charts\Line\Line;

/**
 * The Settings page's charts of a preset pair: the electrical magnitude and phase of every labelled speaker path in one
 * graph each, one colour per speaker group in drawing order. Shared by sdwa5-dsp:stack-report and the overview page.
 */
final class StackCharts
{
    /** The DCX input each 8x8 output feeds, as wired for the event */
    public const FEED = ['out5' => 'A', 'out6' => 'B'];

    /** Output labels in drawing order, as wired for the event */
    public const LABELS = ['out3' => 'SKRAM', 'out4' => 'Flexy', 'out5' => 'Top L', 'out6' => 'Top R'];

    /** Number of logarithmically spaced steps across the displayed frequency range */
    private const STEPS = 300;

    /** Range of the magnitude chart in dB; a line ends at the floor, and a louder path raises the ceiling */
    private const FLOOR_DB = -30.0;
    private const CEILING_DB = 6.0;

    /**
     * The stack of a saved 8x8 dump and an optional DCX state file.
     *
     * @param array<string, string> $feed
     * @param array<string, string> $labels
     *
     * @throws \InvalidArgumentException when a file cannot be read or holds no DCX values
     * @throws \JsonException            when the DCX file is no JSON
     */
    public static function load(string $dump, ?string $dcx, array $feed = self::FEED, array $labels = self::LABELS): Stack
    {
        $bytes = is_file($dump) ? @file_get_contents($dump) : false;
        if (false === $bytes) {
            throw new \InvalidArgumentException('Cannot read '.$dump.'.');
        }
        $values = null;
        if (null !== $dcx) {
            $json = is_file($dcx) ? @file_get_contents($dcx) : false;
            if (false === $json) {
                throw new \InvalidArgumentException('Cannot read '.$dcx.'.');
            }
            $values = json_decode($json, true, flags: \JSON_THROW_ON_ERROR)['values'] ?? null;
            if (!\is_array($values)) {
                throw new \InvalidArgumentException('Missing DCX values in '.$dcx.'.');
            }
        }

        return Stack::build(Device::fromDump($bytes)->toArray(), $values, $feed, $labels);
    }

    /**
     * Magnitude with gains and phase without pure delay, each one SVG with one colour per speaker group, and their
     * legend. Both ways of the tops share a colour, and Top R is drawn, dashed, only where it differs from Top L.
     *
     * @return array{legend: list<array{color: string, label: string, kind: string}>, magnitude: string, phase: string}
     */
    public static function charts(Stack $stack): array
    {
        $curves = self::curves($stack);

        $legend = $magnitude = $phase = $groups = [];
        foreach ($curves as $name => $ways) {
            $top = 1 === preg_match('/^Top [LR]$/', $name);
            $group = $top ? 'Tops' : $name;
            $groups[$group] ??= \count($groups);
            $color = HallCharts::color($groups[$group]);
            $dashed = 'Top R' === $name;
            $label = $top && !isset($curves['Top R']) ? $group : $name;
            $legend[] = Sections::key($color, $label.(\count($ways) > 1 ? ', low and high way' : ''), $dashed ? 'dash' : 'line');

            $line = static fn (array $points): Line => $dashed
                ? new DashedLine($points, size: SessionCharts::THICK, color: $color)
                : new Line($points, size: SessionCharts::THICK, color: $color);
            foreach ($ways as $points) {
                array_push($magnitude, ...array_map($line, self::above($points['db'], self::FLOOR_DB)));
                $phase[] = $line($points['degrees']);
            }
        }

        $highest = max([0.0, ...array_map(static fn (Line $line): float => $line->maxYValue(), $magnitude)]);

        return [
            'legend' => $legend,
            'magnitude' => SessionCharts::stack(SessionCharts::frequencyPlot($magnitude, 'dB', min: self::FLOOR_DB, max: max(self::CEILING_DB, $highest))),
            'phase' => SessionCharts::stack(SessionCharts::frequencyPlot($phase, '°', min: -180, max: 180)),
        ];
    }

    /**
     * Every labelled speaker path by speaker and way, points as [log10(Hz), value]; Top R only where it differs from Top L.
     *
     * @return array<string, array<string, array{db: list<array{float, float}>, degrees: list<array{float, float}>}>>
     */
    public static function curves(Stack $stack): array
    {
        $curves = [];
        foreach ($stack->paths() as $path) {
            [$name, $way] = [...explode(' · ', $path->label, 2), ''];
            $side = 1 === preg_match('/^Top ([LR])$/', $name, $match) ? $match[1] : null;
            // The DCX names its outputs by side and way ("Left Low"), so the last word pairs the two tops
            $way = substr((string) strrchr(' '.$way, ' '), 1);
            $points = self::points($path);
            if ('R' === $side && $points === ($curves['Top L'][$way] ?? null)) {
                continue;
            }
            $curves[$name][$way] = $points;
        }

        return $curves;
    }

    /**
     * @return array{db: list<array{float, float}>, degrees: list<array{float, float}>} points as [log10(Hz), value]
     */
    private static function points(StackPath $path): array
    {
        $from = log10(SessionReport::PLOT_FROM_HZ);
        $to = log10(SessionReport::PLOT_TO_HZ);
        $db = $degrees = [];
        for ($step = 0; $step <= self::STEPS; ++$step) {
            $logHz = $from + ($to - $from) * $step / self::STEPS;
            $hz = 10 ** $logHz;
            $db[] = [$logHz, $path->db($hz)];
            $degrees[] = [$logHz, $path->degrees($hz)];
        }

        return ['db' => $db, 'degrees' => $degrees];
    }

    /**
     * The parts of a curve at or above a floor, each ending on the floor where the curve crosses it. The chart
     * library does not clip a line at the plot's edge.
     *
     * @param list<array{float, float}> $points
     *
     * @return list<list<array{float, float}>>
     */
    public static function above(array $points, float $floor): array
    {
        $parts = $part = [];
        $previous = null;
        foreach ($points as $point) {
            $inside = $point[1] >= $floor;
            if (null !== $previous && $previous[1] >= $floor !== $inside) {
                $share = ($floor - $previous[1]) / ($point[1] - $previous[1]);
                $part[] = [$previous[0] + $share * ($point[0] - $previous[0]), $floor];
            }
            if ($inside) {
                $part[] = $point;
            } elseif ([] !== $part) {
                $parts[] = $part;
                $part = [];
            }
            $previous = $point;
        }

        return [] === $part ? $parts : [...$parts, $part];
    }
}
