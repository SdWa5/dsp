<?php

namespace App\Tuning\Report;

use App\Tuning\Band;
use App\Tuning\SessionCharts;
use App\Tuning\SessionReport;
use App\Tuning\Statistics;
use Maantje\Charts\Line\Point;

/**
 * Align per take: the shift and polarity align would give Out2, with a prediction band per take group.
 */
final class AlignSection implements ReportSection
{
    /** Fewest runs of a take group that get an align band; with two, t = 12.7 makes it wider than the chart */
    private const MIN_BAND_RUNS = 3;

    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, verdict?: string}
     */
    public function build(SessionTakes $takes): array
    {
        $section = Sections::section(
            'align',
            'Align per take',
            'One dot per take: the shift align would give Out2. A mic that can judge alignment puts the dots of a group close together, inside their band.',
            'What align would do for each crossover take with nothing planted: shift Out2 by S samples (y) so both ways add up best at the crossover, keeping or also inverting its polarity. Inverting and shifting half a period (ca. 10 samples at 2.5 kHz) sound nearly the same, so two dots that far apart in different colours are one answer the mic cannot tell apart. A group of three or more runs gets a band where a further run of the same group lands with 95 % probability; session B\'s mode Q needs it at most ±3 samples wide at R1. p1-align-* stood at R1 and p2-align-* at R2 of session B run 2 (Home rig); a2-full, a3-cut and c1-xo are session A.',
        );
        $names = $points = $refused = $groups = $answers = $missing = [];
        foreach ($takes->named(SessionReport::ALIGN_TAKES) as $name) {
            $take = $takes->takes[$name];
            if (!array_key_exists('align', $take)) {
                $missing[] = $name;
                continue;
            }

            // Solving from the 1/48-octave points aliases the delay, as measured in session B.
            $solution = $take['align'];
            if (null === $solution) {
                $refused[] = "$name: no clear arrival";
                continue;
            }
            $groups[Sections::group($name)][\count($names)] = (float) $solution['delay'];
            $answers[Sections::group($name)][] = \sprintf('%s (%s)', Sections::signed((float) $solution['delay'], 0), $solution['invert'] ? 'shift and invert' : 'shift');
            $points[] = new Point(\count($names), $solution['delay'], $solution['invert'] ? SessionCharts::OUT2 : SessionCharts::OUT1, SessionCharts::DOT);
            $names[] = $name;
        }
        $note = [] === $missing ? null : 'No align solution in '.implode(', ', $missing).'. Re-analyse these takes with tools/reanalyse-take.php.';
        if ([] === $names) {
            return [...$section, 'note' => $note ?? 'No align take with an onset on both ways.', 'list' => $refused];
        }
        $bands = $results = $halves = [];
        foreach ($groups as $group => $delays) {
            $count = \count($delays);
            $half = Statistics::predictionHalfWidth(array_values($delays));
            if (null === $half || $count < self::MIN_BAND_RUNS) {
                $results[] = \sprintf('%s (%d %s): %s, too few takes for a band.', $group, $count, 1 === $count ? 'take' : 'takes', implode(' and ', $answers[$group]));
                continue;
            }
            $halves[] = \sprintf('± %.1f samples (%s)', $half, $group);
            [$mean] = Statistics::meanAndSigma(array_values($delays));
            $results[] = \sprintf('%s (%d takes): a further take lands within ± %.1f samples of the mean %s (95 %%).', $group, $count, $half, Sections::signed($mean));
            [$x0, $x1] = [min(array_keys($delays)) - 0.4, max(array_keys($delays)) + 0.4];
            $bands[] = new Band([[$x0, $mean - $half, $mean + $half], [$x1, $mean - $half, $mean + $half]], SessionCharts::MARK.SessionCharts::BAND_FILL_FADED, SessionCharts::MARK);
        }

        $legend = [Sections::key(SessionCharts::OUT1, 'shift only', 'dot'), Sections::key(SessionCharts::OUT2, 'shift and invert Out2', 'dot')];
        if ([] !== $bands) {
            $legend[] = Sections::key(SessionCharts::MARK, '95 % prediction band of one more run, per take group', 'range');
        }

        $atR1 = array_values($groups['p1-align'] ?? []);
        $atR2 = array_values($groups['p2-align'] ?? []);
        if ([] !== $atR1 && [] !== $atR2) {
            [$r1] = Statistics::meanAndSigma($atR1);
            [$r2] = Statistics::meanAndSigma($atR2);
            $results[] = \sprintf('R1 → R2 moved the mean by %s samples (A7).', Sections::signed($r2 - $r1));
        }
        if ([] !== $refused) {
            $results[] = 'No answer for '.implode('; ', $refused).'.';
        }

        $verdict = [] === $halves ? implode(' ', $results) : 'A further take lands within '.implode(', ', $halves).' of its group\'s mean (95 %).';

        return [...$section, 'result' => implode(' ', $results), 'verdict' => $verdict, 'svg' => SessionCharts::takeChart($names, [$points], 'samples', $bands), 'note' => $note, 'list' => $refused, 'legend' => $legend];
    }
}
