<?php

namespace App\Tuning\Report;

use App\Tuning\SessionCharts;

/**
 * A2 repeatability: mean and ±1 SD band of the a2-full takes, and the A2 verdict.
 */
final class RepeatabilitySection implements ReportSection
{
    /** Pass limit of A2 in dB per third-octave band and in samples of delay, as in HomeBoseTest */
    private const A2_LIMIT = 0.5;

    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    public function build(SessionTakes $takes): array
    {
        $names = $takes->named('/^a2-full-\d+$/');
        $section = Sections::section(
            'repeatability',
            'Repeatability (A2)',
            'The line is the mean of the takes, the band their scatter (±1 SD band): a thin band means the takes repeat. Faded parts lie outside 1 to 8 kHz and are no evidence.',
            '1/12-octave smoothed |H| of both ways over the five full takes; band = mean ± s, s the sample standard deviation (n − 1). The headset mic is deaf below ca. 200 Hz. Zoom chart below: the evaluated range, linked by dashed zoom lines. Pass: in every third-octave band from 1 to 8 kHz the min–max range of the takes is at most 0.5 dB, and the delay of Out2 − Out1 at most 0.5 samples.',
        );
        if ([] === $names) {
            return [...$section, 'note' => 'No a2-full-* takes in these directories.'];
        }
        $svg = Sections::meanBandChart($takes, $names);

        return [...$section, 'result' => self::repeatabilityResult($takes, $names), 'svg' => $svg, 'legend' => [
            Sections::key(SessionCharts::OUT1, 'Out1 (low way), mean in dB of the takes'),
            Sections::key(SessionCharts::OUT1, 'Out1 ±1 SD band of the takes', 'range'),
            Sections::key(SessionCharts::OUT2, 'Out2 (high way), mean in dB of the takes'),
            Sections::key(SessionCharts::OUT2, 'Out2 ±1 SD band of the takes', 'range'),
            Sections::key(SessionCharts::OUT1.SessionCharts::FADED, 'outside the evaluated range', 'faded'),
            Sections::key(SessionCharts::MARK, 'evaluated range 1 to 8 kHz', 'dash'),
        ]];
    }

    /**
     * The A2 verdict as HomeBoseTest::testA2TakesRepeat reads it: per way the widest min–max range over the takes in a
     * third-octave band from FROM_HZ to TO_HZ, and the range of the Out2 − Out1 delay.
     *
     * @param list<string> $names
     */
    private static function repeatabilityResult(SessionTakes $takes, array $names): string
    {
        $worst = [];
        foreach ([0, 1] as $k) {
            $byLabel = [];
            foreach ($names as $name) {
                foreach (Sections::bands($takes->takes[$name]['shots'][$k]) as $band) {
                    $byLabel[$band['label']][] = (float) $band['db'];
                }
            }
            $worst[$k] = [0.0, ''];
            foreach ($byLabel as $label => $values) {
                if (max($values) - min($values) > $worst[$k][0]) {
                    $worst[$k] = [max($values) - min($values), (string) $label];
                }
            }
        }
        $delays = [];
        foreach ($names as $name) {
            [$a, $b] = [$takes->takes[$name]['shots'][0]['transfer'], $takes->takes[$name]['shots'][1]['transfer']];
            if (isset($a['delay'], $b['delay'])) {
                $delays[] = (float) $b['delay'] - (float) $a['delay'];
            }
        }
        $delayRange = [] === $delays ? 0.0 : max($delays) - min($delays);
        [$range, $label] = $worst[0][0] >= $worst[1][0] ? $worst[0] : $worst[1];
        $verdict = match (true) {
            $range > self::A2_LIMIT => "fail at $label",
            $delayRange > self::A2_LIMIT => 'fail in the delay',
            default => 'pass',
        };

        return \sprintf(
            'From 1 to 8 kHz the %d takes stay within %.2f dB of each other in every third-octave band (Out1 %.2f, Out2 %.2f dB), and Out2 − Out1 within %.2f samples: %s, limits 0.5 dB and 0.5 samples.',
            \count($names),
            $range,
            $worst[0][0],
            $worst[1][0],
            $delayRange,
            $verdict,
        );
    }
}
