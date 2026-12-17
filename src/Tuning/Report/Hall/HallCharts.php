<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;
use Maantje\Charts\Annotations\YAxis\YAxisLineAnnotation;
use Maantje\Charts\Line\Line;

/**
 * Curves and charts of the hall page: third-octave curves whose bands below HallTakes::COHERENT fade, differences
 * of two takes, and a magnitude chart with its coherence chart under it.
 */
final class HallCharts
{
    /**
     * Categorical colours in fixed order, one per take of a chart. The dataviz reference palette with yellow and
     * magenta one step darker, so that all seven pass its validator on the light page and on the dark one.
     */
    public const SERIES = ['#257de0', '#f47230', '#00b894', '#d28e05', '#e24d8b', '#008a17', '#6a4ce2'];

    /** Nominal third-octave centres (ISO 266), as the page names a band */
    private const NOMINAL = [20, 25, 31.5, 40, 50, 63, 80, 100, 125, 160, 200, 250, 315, 400, 500, 630, 800, 1000, 1250, 1600, 2000, 2500, 3150, 4000, 5000, 6300, 8000, 10000, 12500, 16000, 20000];

    public static function color(int $index): string
    {
        return self::SERIES[$index % \count(self::SERIES)];
    }

    /**
     * A curve of a transfer's bands: [Hz, dB, coherent].
     *
     * @param list<array{hz: float, db: float, coherence?: float}> $bands
     *
     * @return list<array{float, float, bool}>
     */
    public static function transferCurve(array $bands): array
    {
        return array_map(static fn (array $b): array => [(float) $b['hz'], (float) $b['db'], ($b['coherence'] ?? 1.0) >= HallTakes::COHERENT], $bands);
    }

    /**
     * The coherence of a transfer's bands: [Hz, γ²].
     *
     * @param list<array{hz: float, coherence: float}> $bands
     *
     * @return list<array{float, float}>
     */
    public static function coherenceCurve(array $bands): array
    {
        return array_map(static fn (array $b): array => [(float) $b['hz'], (float) $b['coherence']], $bands);
    }

    /**
     * $a minus $b per band, coherent where both are; bands missing in either are left out.
     *
     * @param list<array{hz: float, db: float, coherence?: float}> $a
     * @param list<array{hz: float, db: float, coherence?: float}> $b
     *
     * @return list<array{float, float, bool}>
     */
    public static function difference(array $a, array $b): array
    {
        $byHz = [];
        foreach ($b as $band) {
            $byHz[(string) round((float) $band['hz'])] = $band;
        }
        $curve = [];
        foreach ($a as $band) {
            $other = $byHz[(string) round((float) $band['hz'])] ?? null;
            if (null !== $other) {
                $coherent = ($band['coherence'] ?? 1.0) >= HallTakes::COHERENT && ($other['coherence'] ?? 1.0) >= HallTakes::COHERENT;
                $curve[] = [(float) $band['hz'], (float) $band['db'] - (float) $other['db'], $coherent];
            }
        }

        return $curve;
    }

    /**
     * The mean dB of the coherent bands, null when none is.
     *
     * @param list<array{float, float, bool}> $curve
     */
    public static function coherentMean(array $curve): ?float
    {
        $values = array_column(array_filter($curve, static fn (array $p): bool => $p[2]), 1);

        return [] === $values ? null : array_sum($values) / \count($values);
    }

    /**
     * The first and last coherent band in Hz, null when none is.
     *
     * @param list<array{float, float, bool}> $curve
     *
     * @return array{float, float}|null
     */
    public static function coherentSpan(array $curve): ?array
    {
        $hz = array_column(array_filter($curve, static fn (array $p): bool => $p[2]), 0);

        return [] === $hz ? null : [min($hz), max($hz)];
    }

    /**
     * Lines of a curve: coherent runs thick in $color, the others thin and faded, or left out with $coherentOnly.
     * Neighbouring runs share their edge point so the curve has no gap.
     *
     * @param list<array{float, float, bool}> $curve [Hz, dB, coherent], ascending
     *
     * @return list<Line>
     */
    public static function lines(array $curve, string $color, bool $coherentOnly = false): array
    {
        $runs = [];
        foreach ($curve as [$hz, $db, $coherent]) {
            $last = array_key_last($runs);
            if (null === $last || $runs[$last]['coherent'] !== $coherent) {
                // Without the faded runs, a coherent run must not start at an incoherent band.
                $edge = null === $last || $coherentOnly ? [] : [$runs[$last]['points'][\count($runs[$last]['points']) - 1]];
                $runs[] = ['coherent' => $coherent, 'points' => $edge];
                $last = array_key_last($runs);
            }
            $runs[$last]['points'][] = [log10($hz), $db];
        }
        $lines = [];
        foreach ($runs as $run) {
            if ($coherentOnly && !$run['coherent']) {
                continue;
            }
            $points = $run['points'];
            if (1 === \count($points)) {
                // A lone coherent band still shows, as a short tick.
                $points[] = [$points[0][0] + 0.005, $points[0][1]];
            }
            $lines[] = $run['coherent']
                ? new Line($points, size: SessionCharts::THICK, color: $color)
                : new Line($points, size: SessionCharts::THIN, color: $color.SessionCharts::FADED);
        }

        return $lines;
    }

    /**
     * Magnitude over the full audio range with the coherence of the same takes under it, in one SVG.
     *
     * @param list<array{curve: list<array{float, float, bool}>, coherence: list<array{float, float}>, color: string}> $series
     */
    public static function transferPanel(array $series): string
    {
        $magnitude = $coherence = [];
        foreach ($series as $s) {
            array_push($magnitude, ...self::lines($s['curve'], $s['color']));
            $coherence[] = new Line(array_map(static fn (array $p): array => [log10($p[0]), $p[1]], $s['coherence']), size: SessionCharts::THIN, color: $s['color']);
        }
        $mark = new YAxisLineAnnotation(y: HallTakes::COHERENT, color: SessionCharts::MARK, size: 1, dash: '6 3', labelBackgroundColor: 'none');

        return SessionCharts::stack(
            SessionCharts::frequencyPlot($magnitude, 'dB'),
            SessionCharts::frequencyPlot($coherence, 'γ²', min: 0.0, max: 1.0, yAnnotations: [$mark], height: SessionCharts::SMALL_HEIGHT),
        );
    }

    /**
     * One chart of curves, incoherent bands faded or, with $coherentOnly, left out; a dashed zero line on request.
     *
     * @param list<array{curve: list<array{float, float, bool}>, color: string}> $series
     */
    public static function curveChart(array $series, string $unit = 'dB', bool $coherentOnly = false, bool $zero = false): string
    {
        $lines = [];
        foreach ($series as $s) {
            array_push($lines, ...self::lines($s['curve'], $s['color'], $coherentOnly));
        }
        $marks = $zero ? [new YAxisLineAnnotation(y: 0.0, color: SessionCharts::MARK, size: 1, dash: '6 3', labelBackgroundColor: 'none')] : [];

        return SessionCharts::frequencyPlot($lines, $unit, yAnnotations: $marks)->render();
    }

    /**
     * Mean values per mic as "F1 +0.2 dB, F2 nothing coherent".
     *
     * @param array<string, float|null> $byMic
     */
    public static function perMic(array $byMic): string
    {
        return implode(', ', array_map(static fn (string $mic, ?float $db): string => $mic.' '.(null === $db ? 'nothing coherent' : self::db($db).' dB'), array_keys($byMic), $byMic));
    }

    /**
     * A band centre by its nominal name, 160 Hz or 2.5 kHz for 158.5 and 2511.9 Hz.
     */
    public static function hz(float $hz): string
    {
        $nominal = self::NOMINAL[0];
        foreach (self::NOMINAL as $candidate) {
            if (abs(log($candidate / $hz)) < abs(log($nominal / $hz))) {
                $nominal = $candidate;
            }
        }

        $trim = static fn (float $v): string => rtrim(rtrim(\sprintf('%.2f', $v), '0'), '.');

        return $nominal >= 1000 ? $trim($nominal / 1000).' kHz' : $trim($nominal).' Hz';
    }

    /**
     * A dB value with a real minus sign, or "–" for null.
     */
    public static function db(?float $value, int $decimals = 1): string
    {
        if (null === $value) {
            return '–';
        }

        // −0.0 reads as a sign that is not there.
        return 0.0 === round($value, $decimals) ? \sprintf('%.*f', $decimals, 0.0) : Sections::signed($value, $decimals);
    }
}
