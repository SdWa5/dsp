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
 * The stack view's charts of a preset pair: the electrical magnitude and phase of every labelled speaker path in one
 * graph each, one colour per path in drawing order. Shared by sdwa5-dsp:stack-report and the overview page.
 */
final class StackCharts
{
    /** The DCX input each 8x8 output feeds, as wired for the event */
    public const FEED = ['out5' => 'A', 'out6' => 'B'];

    /** Output labels in drawing order, as wired for the event */
    public const LABELS = ['out3' => 'SKRAM', 'out4' => 'Flexy', 'out5' => 'Top L', 'out6' => 'Top R'];

    /** Number of logarithmically spaced steps across the displayed frequency range */
    private const STEPS = 300;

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
     * Magnitude with gains and phase without pure delay, each one SVG with every path, and their legend.
     *
     * @return array{legend: list<array{color: string, label: string, kind: string}>, magnitude: string, phase: string}
     */
    public static function charts(Stack $stack): array
    {
        $legend = $magnitude = $phase = [];
        $from = log10(SessionReport::PLOT_FROM_HZ);
        $to = log10(SessionReport::PLOT_TO_HZ);
        foreach ($stack->paths() as $index => $path) {
            $color = HallCharts::color($index);
            $legend[] = Sections::key($color, $path->label);
            $db = $degrees = [];
            for ($step = 0; $step <= self::STEPS; ++$step) {
                $logHz = $from + ($to - $from) * $step / self::STEPS;
                $hz = 10 ** $logHz;
                $db[] = [$logHz, $path->db($hz)];
                $degrees[] = [$logHz, $path->degrees($hz)];
            }

            $magnitude[] = new Line($db, size: SessionCharts::THICK, color: $color);
            $phase[] = new Line($degrees, size: SessionCharts::THICK, color: $color);
        }

        return [
            'legend' => $legend,
            'magnitude' => SessionCharts::stack(SessionCharts::frequencyPlot($magnitude, 'dB')),
            'phase' => SessionCharts::stack(SessionCharts::frequencyPlot($phase, '°', min: -180, max: 180)),
        ];
    }
}
