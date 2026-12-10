<?php

namespace App\Tuning;

use Maantje\Charts\Annotations\YAxis\YAxisLineAnnotation;
use Maantje\Charts\Line\Line;

/**
 * The session report's SNR section: signal minus the background noise of the take's silent lead per octave,
 * per take group as mean ± 1 SD with the evaluated range and a zoom chart like the other plots (Snr, takes from
 * 1.30.0 on).
 */
final class SessionNoise
{
    /**
     * @param array<string, array<string, mixed>> $takes raw take JSON by name
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>}
     */
    public static function section(array $takes): array
    {
        $section = [
            'id' => 'noise',
            'title' => 'Signal to noise',
            'result' => null,
            'read' => 'One chart per take group: the line is the mean SNR of the takes per octave, the band their scatter (±1 SD band). Below the dashed 10 dB line a crossing is unreliable. Faded parts lie outside 1 to 8 kHz.',
            'method' => 'Each laptop-rig take starts with 0.5 s of silence before its first shot. Its octave levels from 50 ms in to 100 ms before the first shot are the noise of that take, and each shot\'s analysed periods are the signal. The crossings are where the SNR curves of two shots next to each other in frequency meet; check flags them "noisy" below 10 dB. Band = mean ± s, s the sample standard deviation (n − 1). Zoom chart below each: the evaluated range, linked by dashed zoom lines.',
            'svg' => null,
            'note' => null,
            'list' => [],
            'legend' => [],
        ];
        $groups = $rows = [];
        foreach ($takes as $name => $take) {
            $set = TakeSet::fromArray($take);
            if ([] === $set->snr) {
                continue;
            }
            $groups[preg_replace('/-\d+$/', '', $name) ?? $name][] = $set;
            $crossings = array_map(
                static fn (array $c): string => \sprintf('%s/%s %s Hz %.1f dB', $set->shots[$c['low']]->label, $set->shots[$c['high']]->label, SessionReport::hz(log10($c['hz'])), $c['db']),
                Snr::crossings($set->snr, Snr::centres($set)),
            );
            $rows[] = $name.': '.([] === $crossings ? 'no crossing' : 'crossing '.implode(', ', $crossings));
        }
        if ([] === $groups) {
            return [...$section, 'note' => 'No take stores a noise reading yet; laptop-rig takes do from 1.30.0 on.'];
        }
        $panels = [];
        $first = reset($groups)[0];
        [$a, $b] = [$first->shots[0]->label, $first->shots[1]->label ?? 'second shot'];
        foreach ($groups as $group => $sets) {
            $panels[] = ['title' => \sprintf('%s (%d %s)', $group, \count($sets), 1 === \count($sets) ? 'take' : 'takes'), 'svg' => self::chart($sets)];
        }

        return [
            ...$section,
            'panels' => $panels,
            'list' => $rows,
            'legend' => [
                ['color' => SessionCharts::OUT1, 'label' => $a.', mean SNR in dB of the takes', 'kind' => 'line'],
                ['color' => SessionCharts::OUT1, 'label' => $a.' ±1 SD band of the takes', 'kind' => 'range'],
                ['color' => SessionCharts::OUT2, 'label' => $b.', mean SNR in dB of the takes', 'kind' => 'line'],
                ['color' => SessionCharts::OUT2, 'label' => $b.' ±1 SD band of the takes', 'kind' => 'range'],
                ['color' => SessionCharts::OUT1.SessionCharts::FADED, 'label' => 'outside the evaluated range', 'kind' => 'faded'],
                ['color' => SessionCharts::MARK, 'label' => 'evaluated range 1 to 8 kHz, warning limit 10 dB', 'kind' => 'dash'],
            ],
        ];
    }

    /**
     * Mean ± 1 SD of the first two shots, if each plays one output, over the takes of one group, faded outside the evaluated range, with
     * the 10 dB limit and a zoom chart of the evaluated range.
     *
     * @param non-empty-list<TakeSet> $sets
     */
    private static function chart(array $sets): string
    {
        [$from, $to] = [SessionReport::FROM_HZ, SessionReport::TO_HZ];
        $limit = static fn (): YAxisLineAnnotation => new YAxisLineAnnotation(y: Snr::WARN_DB, color: SessionCharts::MARK, size: 1, dash: '6 3', labelBackgroundColor: 'none');
        $lines = $bands = $zoomLines = $zoomBands = [];
        foreach ([0 => SessionCharts::OUT1, 1 => SessionCharts::OUT2] as $k => $color) {
            $perTake = array_values(array_filter(array_map(
                static fn (TakeSet $set): ?array => isset($set->snr[$k]) && 1 === \count($set->shots[$k]->outputs) ? array_map(static fn (array $o): array => [log10($o['hz']), $o['db']], $set->snr[$k]) : null,
                $sets,
            )));
            if ([] === $perTake) {
                continue;
            }
            $envelope = Statistics::deviation($perTake);
            $band = array_map(static fn (array $e): array => [$e[0], $e[1], $e[2]], $envelope);
            $mean = array_map(static fn (array $e): array => [$e[0], $e[3]], $envelope);
            array_push($bands, ...SessionCharts::fadedBand($band, $color, $from, $to));
            $lines[] = new Line($mean, size: SessionCharts::THIN, color: $color);
            $zoomBands[] = new Band(SessionCharts::split($band, $from, $to)[1], $color.SessionCharts::BAND_FILL, $color.SessionCharts::FADED);
            $zoomLines[] = new Line(SessionCharts::split($mean, $from, $to)[1], size: SessionCharts::THIN, color: $color);
        }
        $upper = SessionCharts::frequencyPlot($lines, 'dB', SessionCharts::rangeMarks($from, $to), yAnnotations: [$limit()], bands: $bands);

        return SessionCharts::zoomChart($upper, $zoomLines, $zoomBands, yAnnotations: [$limit()]);
    }
}
