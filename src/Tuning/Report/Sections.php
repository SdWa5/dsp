<?php

namespace App\Tuning\Report;

use App\Tuning\Band;
use App\Tuning\SessionCharts;
use App\Tuning\SessionReport;
use App\Tuning\Statistics;
use Maantje\Charts\Line\Line;

/**
 * Helpers the report sections share: the empty section, legend keys, signed numbers, the third-octave bands and
 * smoothed |H| of a shot, and the mean-and-band chart of several takes.
 */
final class Sections
{
    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    public static function section(string $id, string $title, string $read, string $method): array
    {
        return ['id' => $id, 'title' => $title, 'result' => null, 'read' => $read, 'method' => $method, 'svg' => null, 'note' => null, 'list' => [], 'legend' => []];
    }

    /**
     * One legend entry; kind is line, faded, dash, dot or range.
     *
     * @return array{color: string, label: string, kind: string}
     */
    public static function key(string $color, string $label, string $kind = 'line'): array
    {
        return ['color' => $color, 'label' => $label, 'kind' => $kind];
    }

    /**
     * A signed number with a real minus sign, +1.5 or −2.0.
     */
    public static function signed(float $value, int $decimals = 1): string
    {
        return str_replace('-', '−', \sprintf('%+.*f', $decimals, $value));
    }

    /**
     * A take's group: its name without the trailing run number, c1-xo for c1-xo-3.
     */
    public static function group(string $name): string
    {
        return preg_replace('/-\d+$/', '', $name) ?? $name;
    }

    /**
     * The shot's third-octave bands from FROM_HZ to TO_HZ.
     *
     * @param array<string, mixed> $shot
     *
     * @return list<array{hz: float, label: string, db: float}>
     */
    public static function bands(array $shot): array
    {
        return array_values(array_filter(
            $shot['transfer']['bands'],
            static fn (array $band): bool => $band['hz'] >= SessionReport::FROM_HZ * 0.99 && $band['hz'] <= SessionReport::TO_HZ * 1.01,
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
    public static function smoothed(array $shot, int $perOctave = 12, float $from = SessionReport::FROM_HZ, float $to = SessionReport::TO_HZ): array
    {
        if (!isset($shot['points']) || [] === $shot['points']) {
            return array_map(static fn (array $band): array => [log10($band['hz']), (float) $band['db']], self::bands($shot));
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
     * The mean level of a curve between two frequencies, both included.
     *
     * @param list<array{float, float}> $curve points as [log10(Hz), dB], as smoothed() returns them
     *
     * @throws \LogicException when no point lies in the range
     */
    public static function bandMean(array $curve, float $from, float $to): float
    {
        $values = array_column(array_filter($curve, static fn (array $p): bool => $p[0] >= log10($from) && $p[0] <= log10($to)), 1);
        if ([] === $values) {
            throw new \LogicException(\sprintf('No points between %s and %s Hz.', $from, $to));
        }

        return array_sum($values) / \count($values);
    }

    /**
     * Out1 and Out2 of several takes as mean lines with a ±1 SD band, the band faded outside the evaluated range,
     * and the zoom chart of that range below.
     *
     * @param list<string> $names at least two takes
     */
    public static function meanBandChart(SessionTakes $takes, array $names): string
    {
        return self::bandChart($takes, [[$names, 0, SessionCharts::OUT1], [$names, 1, SessionCharts::OUT2]]);
    }

    /**
     * One mean line with a ±1 SD band per series, the band faded outside the evaluated range, and the zoom chart of
     * that range below.
     *
     * @param list<array{list<string>, int, string}> $series takes (at least two), shot index and colour
     */
    public static function bandChart(SessionTakes $takes, array $series): string
    {
        [$from, $to] = [SessionReport::FROM_HZ, SessionReport::TO_HZ];
        $lines = $bands = $zoomLines = $zoomBands = [];
        foreach ($series as [$names, $k, $color]) {
            $envelope = Statistics::deviation($takes->perTake($names, $k));
            $band = array_map(static fn (array $e): array => [$e[0], $e[1], $e[2]], $envelope);
            $mean = array_map(static fn (array $e): array => [$e[0], $e[3]], $envelope);
            array_push($bands, ...SessionCharts::fadedBand($band, $color, $from, $to));
            $lines[] = new Line($mean, size: SessionCharts::THIN, color: $color);
            $zoomBands[] = new Band(SessionCharts::split($band, $from, $to)[1], $color.SessionCharts::BAND_FILL, $color.SessionCharts::FADED);
            $zoomLines[] = new Line(SessionCharts::split($mean, $from, $to)[1], size: SessionCharts::THIN, color: $color);
        }

        return SessionCharts::zoomChart(SessionCharts::frequencyPlot($lines, 'dB', SessionCharts::rangeMarks($from, $to), bands: $bands), $zoomLines, $zoomBands);
    }
}
