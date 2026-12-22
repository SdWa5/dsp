<?php

namespace App\Tuning\Report;

use App\Filter\Chain;
use App\Tuning\Band;
use App\Tuning\SessionCharts;
use App\Tuning\SessionReport;
use App\Tuning\Statistics;
use Maantje\Charts\Annotations\XAxis\XAxisLineAnnotation;
use Maantje\Charts\Line\Line;

/**
 * A3 planted cut: the measured change of a3-cut over a2-full-1 against the Chain::output prediction.
 */
final class CutSection implements ReportSection
{
    /** Pass limit of A3 in dB, as in HomeBoseTest */
    private const A3_LIMIT = 1.0;

    /**
     * Measured minus predicted as in HomeBoseTest::testA3CutMatchesThePrediction.
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    public function build(SessionTakes $takes): array
    {
        $section = Sections::section(
            'cut',
            'Planted cut (A3)',
            'Blue is the measured change, black the predicted one; a pass keeps the measured line inside the grey acceptance band. Faded parts lie outside 1 to 8 kHz.',
            'Change of Out1 between take a2-full-1 and take a3-cut, which adds a −6 dB PEQ at 2520 Hz: measured, 1/12-octave smoothed, against what Chain::output predicts. The blue band around the measured line is the ± √2 · s band, with s the sample standard deviation of the five full takes of A2, because the change is the difference of two takes; the grey band is the acceptance band, the prediction ± 1 dB. Zoom chart below: the evaluated range 1 to 8 kHz. Pass: every third-octave band from 1 to 8 kHz inside the acceptance band.',
        );
        if (!isset($takes->takes['a3-cut'], $takes->takes['a2-full-1'])) {
            return [...$section, 'note' => 'Needs the takes a3-cut and a2-full-1.'];
        }
        $cutTake = $takes->takes['a3-cut'];
        $baseTake = $takes->takes['a2-full-1'];
        $predictedCut = Chain::output($cutTake['settings']['out1']);
        $predictedBase = Chain::output($baseTake['settings']['out1']);
        $cutPoints = Sections::smoothed($cutTake['shots'][0], from: SessionReport::PLOT_FROM_HZ, to: SessionReport::PLOT_TO_HZ);
        $basePoints = Sections::smoothed($baseTake['shots'][0], from: SessionReport::PLOT_FROM_HZ, to: SessionReport::PLOT_TO_HZ);
        $measured = $predicted = $tolerance = [];
        if (array_column($cutPoints, 0) === array_column($basePoints, 0)) {
            foreach ($cutPoints as $i => [$x, $db]) {
                $measured[] = [$x, $db - $basePoints[$i][1]];
            }
        } else {
            $base = array_column(Sections::bands($baseTake['shots'][0]), 'db', 'label');
            foreach (Sections::bands($cutTake['shots'][0]) as $band) {
                $measured[] = [log10($band['hz']), $band['db'] - $base[$band['label']]];
            }
        }
        foreach ($measured as [$x]) {
            $hz = 10 ** $x;
            $change = $predictedCut->db($hz) - $predictedBase->db($hz);
            $predicted[] = [$x, $change];
            if ($hz >= SessionReport::FROM_HZ * 0.99 && $hz <= SessionReport::TO_HZ * 1.01) {
                $tolerance[] = [$x, $change - 1.0, $change + 1.0];
            }
        }

        $bands = [new Band($tolerance, SessionCharts::MARK.SessionCharts::BAND_FILL_FADED, SessionCharts::MARK)];
        $repeats = $takes->perTake($takes->named('/^a2-full-\d+$/'), 0);
        if (\count($repeats) > 1 && array_column($repeats[0], 0) === array_column($measured, 0)) {
            $noise = [];
            foreach (Statistics::deviation($repeats) as $i => [$x, $low, , $mean]) {
                // a3-cut minus a2-full-1: the difference of two takes that each scatter by s scatters by √2 · s
                $sd = M_SQRT2 * ($mean - $low);
                $noise[] = [$x, $measured[$i][1] - $sd, $measured[$i][1] + $sd];
            }
            array_push($bands, ...SessionCharts::fadedBand($noise, SessionCharts::OUT1, SessionReport::FROM_HZ, SessionReport::TO_HZ));
        }
        $peak = new XAxisLineAnnotation(x: log10(2520.0), color: SessionCharts::MARK, size: 1, dash: '4 4', labelBackgroundColor: 'none');
        $upper = SessionCharts::frequencyPlot([
            new Line($predicted, size: SessionCharts::THIN, color: 'currentColor'),
            new Line($measured, size: SessionCharts::THICK, color: SessionCharts::OUT1),
        ], 'dB', [
            ...SessionCharts::rangeMarks(SessionReport::FROM_HZ, SessionReport::TO_HZ),
            $peak,
        ], bands: $bands);

        return [...$section, 'result' => self::cutResult($baseTake, $cutTake), 'svg' => SessionCharts::zoomChart($upper, [
            new Line(SessionCharts::split($predicted, SessionReport::FROM_HZ, SessionReport::TO_HZ)[1], size: SessionCharts::THIN, color: 'currentColor'),
            new Line(SessionCharts::split($measured, SessionReport::FROM_HZ, SessionReport::TO_HZ)[1], size: SessionCharts::THIN, color: SessionCharts::OUT1),
        ], $bands, [$peak]), 'legend' => [
            Sections::key(SessionCharts::OUT1, 'measured change'),
            Sections::key(SessionCharts::OUT1, '± √2 · s band, s the sample standard deviation of the A2 takes', 'range'),
            Sections::key(SessionCharts::OUT1.SessionCharts::FADED, 'measured, outside the evaluated range', 'faded'),
            Sections::key('currentColor', 'predicted change'),
            Sections::key(SessionCharts::MARK, 'acceptance band, prediction ± 1 dB', 'range'),
            Sections::key(SessionCharts::MARK, 'evaluated range 1 to 8 kHz and the planted 2520 Hz', 'dash'),
        ]];
    }

    /**
     * The A3 verdict as HomeBoseTest::testA3CutMatchesThePrediction reads it: the worst |measured − predicted|
     * change over the third-octave bands of shot 0 from FROM_HZ to TO_HZ.
     *
     * @param array<string, mixed> $baseTake
     * @param array<string, mixed> $cutTake
     */
    private static function cutResult(array $baseTake, array $cutTake): string
    {
        $predictedCut = Chain::output($cutTake['settings']['out1']);
        $predictedBase = Chain::output($baseTake['settings']['out1']);
        $base = array_column(Sections::bands($baseTake['shots'][0]), 'db', 'label');
        [$worst, $at] = [0.0, ''];
        foreach (Sections::bands($cutTake['shots'][0]) as $band) {
            if (!isset($base[$band['label']])) {
                continue;
            }
            $predicted = $predictedCut->db($band['hz']) - $predictedBase->db($band['hz']);
            $error = abs($band['db'] - $base[$band['label']] - $predicted);
            if ($error > $worst) {
                [$worst, $at] = [$error, $band['label']];
            }
        }

        return \sprintf(
            'The measured change stays within %.2f dB of the prediction in every third-octave band from 1 to 8 kHz (worst at %s): %s, limit 1 dB.',
            $worst,
            str_replace('kHz', ' kHz', $at),
            $worst > self::A3_LIMIT ? 'fail at '.str_replace('kHz', ' kHz', $at) : 'pass',
        );
    }
}
