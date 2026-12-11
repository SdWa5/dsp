<?php

namespace App\Tuning\Report;

use App\Filter\Complex;
use App\Filter\Crossover;
use App\Protocol\Scale;
use App\Tuning\ComplexResponse;
use App\Tuning\SessionCharts;
use App\Tuning\SessionReport;
use App\Tuning\Statistics;
use App\Tuning\TakeSet;
use Maantje\Charts\Annotations\XAxis\XAxisLineAnnotation;
use Maantje\Charts\Line\Line;

/**
 * Fake 2-way: the LK-24 crossover in theory and as measured by c1-xo minus a2-full.
 */
final class TwoWaySection implements ReportSection
{
    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    public function build(SessionTakes $takes): array
    {
        $section = Sections::section(
            'two-way',
            'Fake 2-way',
            'The filters used in the align tests: Out1 low-pass and Out2 high-pass. The ways overlap near 2520 Hz, where their relative delay and polarity determine how they sum. The thick lines are the filters as measured, the thin ones theory.',
            'LK-24 at frequency index 210, computed with App\\Filter\\Crossover at 48 kHz. The sum adds the complex responses before converting to dB. Measured filter = mean crossover take (c1-xo) minus mean full-range take (a2-full), same rig, 1/12 octave; band ± √(s_xo² + s_full²), the scatter of one take pair. The measured sum is the c1-xo shot with both outputs minus the complex mean of the a2-full Out1 and Out2 shots (one full-range box); combining separate shots holds because their timing repeats within 0.5 samples (A2). The headset mic is deaf below ca. 200 Hz.',
        );
        $corner = Scale::indexToHz(210);
        $lowPass = new Crossover(10, $corner, high: false);
        $highPass = new Crossover(10, $corner, high: true);
        $low = $high = $sum = [];
        $deviation = 0.0;
        $steps = (int) ceil(48 * log(SessionReport::PLOT_TO_HZ / SessionReport::PLOT_FROM_HZ, 2));
        for ($step = 0; $step <= $steps; ++$step) {
            $hz = min(SessionReport::PLOT_TO_HZ, SessionReport::PLOT_FROM_HZ * 2 ** ($step / 48));
            $x = log10($hz);
            [$lr, $li] = $lowPass->at($hz);
            [$hr, $hi] = $highPass->at($hz);
            $low[] = [$x, Complex::db([$lr, $li])];
            $high[] = [$x, Complex::db([$hr, $hi])];
            $sumDb = Complex::db([$lr + $hr, $li + $hi]);
            $sum[] = [$x, $sumDb];
            $deviation = max($deviation, abs($sumDb));
        }
        $deviation = max(0.01, ceil(100 * $deviation) / 100);
        $cornerMark = new XAxisLineAnnotation(x: log10($corner), color: SessionCharts::MARK, size: 1, dash: '4 4', labelBackgroundColor: 'none');
        $result = \sprintf('Each way −%.1f dB at %.0f Hz. The sum stays within ±%.2f dB of 0 dB from 20 Hz to 20 kHz.', abs($lowPass->db($corner)), $corner, $deviation);
        $theory = [
            new Line($low, size: SessionCharts::THIN, color: SessionCharts::OUT1),
            new Line($high, size: SessionCharts::THIN, color: SessionCharts::OUT2),
            new Line($sum, size: SessionCharts::THIN, color: SessionCharts::MARK),
        ];
        $legend = [
            Sections::key(SessionCharts::OUT1, 'Out1 low-pass, theory'),
            Sections::key(SessionCharts::OUT2, 'Out2 high-pass, theory'),
            Sections::key(SessionCharts::MARK, 'Sum, theory'),
        ];

        $measured = self::measuredFilters($takes);
        if (\is_string($measured)) {
            return [...$section,
                'result' => $result,
                'note' => $measured,
                'svg' => SessionCharts::frequencyPlot($theory, 'dB', [$cornerMark], min: -40.0, max: 6.0)->render(),
                'legend' => $legend,
            ];
        }

        $lines = $bands = $atCorner = [];
        foreach ([SessionCharts::OUT1, SessionCharts::OUT2, SessionCharts::MARK] as $k => $color) {
            [$mean, $band] = $measured[$k];
            array_push($bands, ...SessionCharts::fadedBand($band, $color, SessionReport::FROM_HZ, SessionReport::TO_HZ));
            $lines[] = new Line($mean, size: SessionCharts::THICK, color: $color);
            $atCorner[] = Sections::signed(self::at($mean, log10($corner)));
        }
        $result .= \sprintf(' Measured c1-xo minus a2-full at %.0f Hz: Out1 %s dB, Out2 %s dB, sum %s dB (theory −6.0, −6.0, 0.0).', $corner, ...$atCorner);
        $annotations = [$cornerMark, ...SessionCharts::rangeMarks(SessionReport::FROM_HZ, SessionReport::TO_HZ)];
        $upper = SessionCharts::frequencyPlot([...$lines, ...$theory], 'dB', $annotations, min: -40.0, max: 6.0, bands: $bands);

        return [...$section,
            'read' => $section['read'].' Zoom chart below: the evaluated range.',
            'result' => $result,
            'svg' => SessionCharts::zoomChart($upper, [...$lines, ...$theory], $bands, [$cornerMark], 'dB', SessionReport::FROM_HZ, SessionReport::TO_HZ),
            'legend' => [
                Sections::key(SessionCharts::OUT1, 'Out1 measured'),
                Sections::key(SessionCharts::OUT1, 'Out1 ±1 SD band', 'range'),
                Sections::key(SessionCharts::OUT2, 'Out2 measured'),
                Sections::key(SessionCharts::OUT2, 'Out2 ±1 SD band', 'range'),
                Sections::key(SessionCharts::MARK, 'Sum measured'),
                Sections::key(SessionCharts::MARK, 'Sum ±1 SD band', 'range'),
                ...$legend,
                Sections::key(SessionCharts::MARK, 'outside the evaluated range', 'faded'),
                Sections::key(SessionCharts::MARK, 'evaluated range 1 to 8 kHz', 'dash'),
            ],
        ];
    }

    /**
     * Index 0 Out1, 1 Out2, 2 sum: the mean c1-xo take minus the mean a2-full take as [log10(Hz), dB], and its band
     * ± √(s_xo² + s_full²). The sum compares the c1-xo shot with both outputs to the complex mean of the a2-full solo
     * shots. A note instead when the takes or the sum shot are missing or the grids differ.
     *
     * @return list<array{list<array{float, float}>, list<array{float, float, float}>}>|string
     */
    private static function measuredFilters(SessionTakes $takes): array|string
    {
        $full = $takes->named('/^a2-full-\d+$/');
        $crossover = $takes->named('/^c1-xo-\d+$/');
        if (\count($full) < 2 || \count($crossover) < 2) {
            return 'No c1-xo and a2-full takes for a measured line.';
        }
        foreach ($crossover as $name) {
            if (\count($takes->takes[$name]['shots']) < 3) {
                return 'No c1-xo and a2-full takes for a measured line.';
            }
        }
        $ways = [];
        foreach ([[[0], [0]], [[1], [1]], [[0, 1], [2]]] as [$fullShots, $crossoverShots]) {
            $f = Statistics::deviation(self::complexPerTake($takes, $full, $fullShots));
            $c = Statistics::deviation(self::complexPerTake($takes, $crossover, $crossoverShots));
            if (array_column($f, 0) !== array_column($c, 0)) {
                return 'Take grids differ; no measured line.';
            }
            $mean = $band = [];
            foreach ($c as $i => [$x, $cLow, , $cMean]) {
                $difference = $cMean - $f[$i][3];
                $sd = sqrt(($cMean - $cLow) ** 2 + ($f[$i][3] - $f[$i][1]) ** 2);
                $mean[] = [$x, $difference];
                $band[] = [$x, $difference - $sd, $difference + $sd];
            }
            $ways[] = [$mean, $band];
        }

        return $ways;
    }

    /**
     * Per named take the complex mean of the listed shots with their aligned delay put back, 1/12-octave smoothed,
     * as [log10(Hz), dB] within the plot range. The mean, not the sum, so two full-range solo shots stand for one
     * box and compare to a crossover sum shot at 0 dB.
     *
     * @param list<string>        $names
     * @param non-empty-list<int> $shots
     *
     * @return list<list<array{float, float}>>
     */
    private static function complexPerTake(SessionTakes $takes, array $names, array $shots): array
    {
        $lines = [];
        foreach ($names as $name) {
            $transfers = TakeSet::fromArray($takes->takes[$name])->transfers;
            $sum = ComplexResponse::fromTransfer($transfers[$shots[0]]);
            foreach (\array_slice($shots, 1) as $k) {
                $sum = $sum->plus(ComplexResponse::fromTransfer($transfers[$k]));
            }
            $smoothed = $sum->scaled(-20 * log10(\count($shots)))->smoothed(1 / 12);
            $line = [];
            foreach ($smoothed->freqs as $i => $hz) {
                if ($hz >= SessionReport::PLOT_FROM_HZ && $hz <= SessionReport::PLOT_TO_HZ) {
                    $line[] = [log10($hz), $smoothed->db[$i]];
                }
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * The y at $x, interpolated linearly between the neighbouring points; NAN outside the points.
     *
     * @param list<array{float, float}> $points
     */
    private static function at(array $points, float $x): float
    {
        foreach ($points as $i => [$x1, $y1]) {
            if ($i > 0 && $x1 >= $x) {
                [$x0, $y0] = $points[$i - 1];

                return $y0 + ($y1 - $y0) * ($x - $x0) / ($x1 - $x0);
            }
        }

        return \NAN;
    }
}
