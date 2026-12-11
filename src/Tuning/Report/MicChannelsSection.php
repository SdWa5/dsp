<?php

namespace App\Tuning\Report;

use App\Tuning\SessionCharts;
use App\Tuning\SessionReport;
use App\Tuning\Statistics;
use Maantje\Charts\Line\Line;

/**
 * Mic channels: coherence between the two capture channels of the headset and the built-in mic.
 */
final class MicChannelsSection implements ReportSection
{
    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    public function build(SessionTakes $takes): array
    {
        $section = Sections::section(
            'mic-channels',
            'Mic channels',
            'Near 1 means both channels carry one capsule; falling with frequency means two capsules a few cm apart.',
            'Coherence γ² between the two capture channels at 1/12 octave, the band is the random error band of γ² after Bendat & Piersol, γ² ± γ² · √2 (1 − γ²) / (|γ| √n_d) for n_d averaged segments: the headset as used in the takes (a2-full-2) and the built-in mic of the notebook, which recorded speaker-test -t pink (pink noise, not periodic). The gate reads the gate range 1 to 4 kHz; faded outside. Zoom chart below: the gate range.',
        );
        if (null === $takes->micChannels) {
            return [...$section, 'note' => 'No mic-channels.json in these directories.'];
        }
        $lines = $bands = [];
        foreach (['headset' => SessionCharts::OUT1, 'internal' => SessionCharts::OUT2] as $source => $color) {
            $points = [];
            foreach ($takes->micChannels[$source]['points'] ?? [] as $point) {
                if ($point['hz'] >= SessionReport::PLOT_FROM_HZ * 0.99 && $point['hz'] <= SessionReport::PLOT_TO_HZ * 1.01) {
                    $points[] = [log10($point['hz']), $point['coherence']];
                }
            }
            $mean = Statistics::averaged($points);
            $segments = (int) ($takes->micChannels[$source]['segments'] ?? 0);
            $band = array_map(static fn (array $p): array => [$p[0], ...Statistics::coherenceBand($p[1], $segments)], $mean);
            array_push($bands, ...SessionCharts::fadedBand($band, $color, SessionReport::FROM_HZ, SessionReport::GATE_TO_HZ));
            $lines[] = new Line($mean, size: SessionCharts::THIN, color: $color);
        }
        $upper = SessionCharts::frequencyPlot($lines, 'γ²', SessionCharts::rangeMarks(SessionReport::FROM_HZ, SessionReport::GATE_TO_HZ), 0.0, 1.0, bands: $bands);

        return [...$section, 'result' => self::micChannelsResult($takes), 'svg' => SessionCharts::zoomChart($upper, $lines, $bands, [], 'γ²', SessionReport::FROM_HZ, SessionReport::GATE_TO_HZ, 0.0, 1.0), 'legend' => [
            Sections::key(SessionCharts::OUT1, 'headset mic, 1/12-octave mean'),
            Sections::key(SessionCharts::OUT1, 'headset mic, random error band of γ²', 'range'),
            Sections::key(SessionCharts::OUT2, 'notebook built-in mic, 1/12-octave mean'),
            Sections::key(SessionCharts::OUT2, 'notebook built-in mic, random error band of γ²', 'range'),
            Sections::key(SessionCharts::MARK, 'gate range 1 to 4 kHz', 'dash'),
        ]];
    }

    /**
     * Per mic the lowest and highest third-octave γ² of the gate range FROM_HZ to GATE_TO_HZ; no threshold, since no
     * code defines one.
     */
    private static function micChannelsResult(SessionTakes $takes): ?string
    {
        $parts = [];
        foreach (['headset' => 'headset', 'internal' => 'notebook built-in mic'] as $source => $label) {
            $values = [];
            foreach ($takes->micChannels[$source]['bands'] ?? [] as $band) {
                if ($band['hz'] >= SessionReport::FROM_HZ * 0.99 && $band['hz'] <= SessionReport::GATE_TO_HZ * 1.01) {
                    $values[] = (float) $band['coherence'];
                }
            }
            if ([] !== $values) {
                // three decimals where γ² is close to 1, else two
                $decimals = min($values) > 0.99 ? 3 : 2;
                $parts[] = \sprintf('%s %.*f to %.*f', $label, $decimals, min($values), $decimals, max($values));
            }
        }

        return [] === $parts ? null : 'γ² from 1 to 4 kHz: '.implode(', ', $parts).'.';
    }
}
