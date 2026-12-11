<?php

namespace App\Tuning\Report;

use App\Measurement\Response;
use App\Tuning\Band;
use App\Tuning\ComplexResponse;
use App\Tuning\SessionCharts;
use App\Tuning\SessionReport;
use App\Tuning\TakeSet;
use App\Tuning\Tuning;
use Maantje\Charts\Line\Line;
use Maantje\Charts\Line\Point;

/**
 * Verify per case: measured sum after the correction against the predicted sum, one panel per case.
 */
final class VerifySection implements ReportSection
{
    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>}
     */
    public function build(SessionTakes $takes): array
    {
        $section = Sections::section(
            'verify',
            'Verify per case',
            'Each chart compares the measured sum after applying the correction with the predicted sum. Dots are the third-octave band levels the verdict judges; a dot outside the band fails. The curve may leave the band between bands. Faded curves lie outside the evaluated range. Zoom chart below: the evaluated range.',
            'The prediction is made from the full FFT bins of both solo shots with the proposed delay and polarity applied. The verdict compares third-octave bands after removing the mean level difference; the acceptance band is the prediction ± 1 dB shifted by that difference.',
        );
        if ([] === $takes->cases) {
            return [...$section, 'note' => 'No verification cases in these directories.'];
        }

        $panels = $results = [];
        foreach ($takes->cases as $case) {
            $align = json_decode((string) file_get_contents($case['alignPath']), true, flags: \JSON_THROW_ON_ERROR);
            $solution = $align['align'];
            $prediction = $align['align_prediction'];
            $sum = TakeSet::read($case['verifyPath'])->transfers[2];
            $measured = Tuning::curve(ComplexResponse::fromTransfer($sum));
            [$from, $to] = [(float) $solution['from'], (float) $solution['to']];
            $predicted = new Response($prediction['freqs'], $prediction['db']);
            $verdict = Tuning::bandVerdict($sum->bands, $predicted, $from, $to);
            $worst = $verdict['worst'];
            if (null === $worst) {
                $results[] = $case['case'].' has too few bands for a verdict.';
            } else {
                $deviations = array_column($verdict['bands'], 'deviation', 'label');
                $results[] = \sprintf(
                    '%s %s, worst %.2f dB at %s (limit %.1f dB).',
                    $case['case'],
                    $verdict['pass'] ? 'pass' : 'fail',
                    abs($deviations[$worst]),
                    str_replace('kHz', ' kHz', $worst),
                    $verdict['limit'],
                );
            }

            $shift = $verdict['bandOffset'];
            $limit = $verdict['limit'];
            $band = [];
            foreach ($prediction['freqs'] as $i => $hz) {
                if ($hz >= $from && $hz <= $to) {
                    $level = $prediction['db'][$i] + $shift;
                    $band[] = [log10($hz), $level - $limit, $level + $limit];
                }
            }
            $bands = \count($band) > 1 ? [new Band($band, SessionCharts::MARK.SessionCharts::BAND_FILL, SessionCharts::MARK.SessionCharts::FADED)] : [];

            // A dot outside the band is a band the verdict fails.
            $dots = [];
            foreach ($verdict['bands'] as $row) {
                $dots[] = new Point(log10($row['hz']), $predicted->at($row['hz']) + $shift + $row['deviation'], SessionCharts::OUT1, SessionCharts::DOT);
            }

            $lines = [
                ...self::verificationLines($prediction, SessionCharts::MARK, $from, $to),
                ...self::verificationLines($measured, SessionCharts::OUT1, $from, $to),
            ];
            if ([] !== $dots) {
                $lines[] = new Line($dots, size: 0);
            }
            $upper = SessionCharts::frequencyPlot($lines, 'dB', SessionCharts::rangeMarks($from, $to), height: SessionCharts::SMALL_HEIGHT, bands: $bands);
            $panels[] = [
                'title' => $case['case'].' · '.$case['plant'],
                'svg' => SessionCharts::zoomChart($upper, $lines, $bands, [], 'dB', $from, $to),
            ];
        }

        return [...$section, 'result' => implode(' ', $results), 'panels' => $panels, 'legend' => [
            Sections::key(SessionCharts::OUT1, 'Measured sum'),
            Sections::key(SessionCharts::MARK, 'Predicted sum'),
            Sections::key(SessionCharts::MARK, 'acceptance band: prediction ± 1 dB after the band level offset', 'range'),
            Sections::key(SessionCharts::OUT1, 'measured third-octave band level, as judged', 'dot'),
            Sections::key(SessionCharts::MARK, 'outside the evaluated range', 'faded'),
            Sections::key(SessionCharts::MARK, 'evaluated range', 'dash'),
        ]];
    }

    /**
     * @param array{freqs: list<float>, db: list<float>} $curve
     *
     * @return list<Line>
     */
    private static function verificationLines(array $curve, string $color, float $from, float $to): array
    {
        $points = [];
        foreach ($curve['freqs'] as $i => $hz) {
            if ($hz >= SessionReport::PLOT_FROM_HZ && $hz <= SessionReport::PLOT_TO_HZ) {
                $points[] = [log10($hz), $curve['db'][$i]];
            }
        }
        $lines = [];
        foreach (SessionCharts::split($points, $from, $to) as $index => $part) {
            if (\count($part) > 1) {
                $lines[] = new Line($part, size: SessionCharts::THIN, color: 1 === $index ? $color : $color.SessionCharts::FADED);
            }
        }

        return $lines;
    }
}
