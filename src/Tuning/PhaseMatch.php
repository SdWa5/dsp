<?php

namespace App\Tuning;

use App\AutoEq\AutoEq;
use App\Filter\Biquad;
use App\Filter\Section;
use App\Protocol\Channel;
use App\Protocol\Labels;
use App\Protocol\Scale;

/**
 * Tuning step 6: an allpass band on one group so that the phase of both groups matches across their crossover
 * region, where a delay matches it only near one frequency.
 *
 * Matching crossover types come first, because the HPF and LPF types set most of the phase there, so differing
 * ones get a warning. The search tries an Allpass1 (frequency) and an Allpass2 (frequency and Q) on either group,
 * two octaves around the crossing on a coarse grid, then refines the best in single device steps. The loss is the
 * sum loss of Align. An allpass that gains less than MIN_GAIN_DB is not proposed. With a region given as from and
 * to (see Align::region()) the frequency search and its refinement stay inside that region, and the loss covers it.
 *
 * The allpass replaces whatever its band holds, so the search and the prediction run on the measurement with that
 * band taken out. A peak or shelf there gets a warning, a pass filter refuses the step.
 */
final class PhaseMatch
{
    public const ALLPASS1 = 5;
    public const ALLPASS2 = 6;
    private const MIN_GAIN_DB = 0.1;
    /** The search works on at most this many points of the region */
    private const SEARCH_POINTS = 200;

    /**
     * @param array<string, mixed> $state
     * @param non-empty-list<int>  $groupA output channel indices
     * @param non-empty-list<int>  $groupB
     * @param int                  $band   PEQ band index 0..6 for the allpass
     * @param float|null           $from   region in Hz instead of the automatic one, with $to
     *
     * @return array{side: 'a'|'b'|null, type: int, freq: int, q: int, fx: float, from: float, to: float, region: 'auto'|'manual', lossBefore: float, lossAfter: float, after: array<string, mixed>, warnings: list<string>, predicted: ComplexResponse}
     */
    public static function propose(ComplexResponse $a, ComplexResponse $b, array $state, array $groupA, array $groupB, int $band, int $rate = 48000, ?float $from = null, ?float $to = null): array
    {
        foreach ([...$groupA, ...$groupB] as $channel) {
            $current = $state['outputs'][$channel - 8]['peq'][$band];
            if (AutoEq::kept($current) && \in_array($current['type'], [3, 4], true)) {
                throw new \RuntimeException(\sprintf('Band %d of %s holds a %s. Choose a band split whose allpass band holds no pass filter.', $band + 1, Dsp::label($channel), AutoEq::KEPT_TYPES[$current['type']]));
            }
        }
        $warnings = self::crossoverWarnings($state, $groupA, $groupB);
        // The measurement holds what the band does now, and the allpass takes its place
        $current = [
            'a' => Equalise::bands($state['outputs'][$groupA[0] - 8], [$band]),
            'b' => Equalise::bands($state['outputs'][$groupB[0] - 8], [$band]),
        ];
        ['fx' => $fx, 'from' => $from, 'to' => $to, 'region' => $region, 'points' => $points] = Align::region($a, $b, $rate, $from, $to);
        $before = Align::loss($points, 1, 0.0);
        if ('auto' === $region) {
            $centre = Scale::hzToIndex($fx);
            [$low, $high, $lowest, $highest] = [max(0, $centre - 60), min(Scale::FREQ_STEPS, $centre + 60), 0, Scale::FREQ_STEPS];
        } else {
            // The device steps whose frequency lies inside the given region; it spans an octave, 30 steps
            [$low, $high] = [Scale::hzToIndex($from), Scale::hzToIndex($to)];
            $low += Scale::indexToHz($low) < $from ? 1 : 0;
            $high -= Scale::indexToHz($high) > $to ? 1 : 0;
            [$lowest, $highest] = [$low, $high];
        }
        $every = max(1, intdiv(\count($points), self::SEARCH_POINTS));

        $best = null;
        $free = [];
        foreach (['a', 'b'] as $side) {
            $free[$side] = self::without($points, $side, $current[$side], $rate);
            $coarse = array_values(array_filter($free[$side], static fn (int $i): bool => 0 === $i % $every, \ARRAY_FILTER_USE_KEY));
            foreach ([self::ALLPASS1, self::ALLPASS2] as $type) {
                for ($freq = $low; $freq <= $high; $freq += 4) {
                    foreach (self::ALLPASS1 === $type ? [0] : range(0, Scale::Q_STEPS, 10) as $q) {
                        $loss = self::loss($coarse, $side, $type, $freq, $q, $rate);
                        if (null === $best || $loss < $best[0]) {
                            $best = [$loss, $side, $type, $freq, $q];
                        }
                    }
                }
            }
        }
        \assert(null !== $best);
        [, $side, $type, $freq, $q] = $best;
        // Refine on every point in single steps
        $after = self::loss($free[$side], $side, $type, $freq, $q, $rate);
        do {
            $moved = false;
            foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$df, $dq]) {
                if (self::ALLPASS1 === $type && 0 !== $dq) {
                    continue;
                }
                [$f, $g] = [$freq + $df, $q + $dq];
                if ($f < $lowest || $f > $highest || $g < 0 || $g > Scale::Q_STEPS) {
                    continue;
                }
                $loss = self::loss($free[$side], $side, $type, $f, $g, $rate);
                if ($loss < $after - 1e-4) {
                    [$after, $freq, $q, $moved] = [$loss, $f, $g, true];
                }
            }
        } while ($moved);

        $changes = [];
        $predicted = $a->plus($b);
        if ($before - $after >= self::MIN_GAIN_DB) {
            $outputs = 'a' === $side ? $groupA : $groupB;
            foreach ($outputs as $channel) {
                $prefix = 'outputs.'.($channel - 8).'.peq.'.$band;
                $changes += [$prefix.'.type' => $type, $prefix.'.freq' => $freq, $prefix.'.q' => $q, $prefix.'.gain' => Scale::PEQ_GAIN_UNITY, $prefix.'.bypass' => false];
                $changes['outputs.'.($channel - 8).'.eq_bypass'] = false;
            }
            // An allpass in the band is the one of an earlier run and goes without a word
            $output = $state['outputs'][$outputs[0] - 8];
            $old = $output['peq'][$band];
            if (!$old['bypass'] && !($output['eq_bypass'] ?? false) && $old['type'] <= 2 && Scale::PEQ_GAIN_UNITY !== $old['gain']) {
                $warnings[] = \sprintf('Band %d of %s holds a %s of %+.1f dB, which the allpass replaces.', $band + 1, Dsp::label($outputs[0]), Labels::PEQ_TYPES[$old['type']], Scale::peqGainToDb($old['gain']));
            }
            $allpass = self::allpass($type, $freq, $q);
            $predicted = 'a' === $side
                ? $a->over($current['a'])->times($allpass)->plus($b)
                : $a->plus($b->over($current['b'])->times($allpass));
        }

        return [
            'side' => [] === $changes ? null : $side,
            'type' => $type,
            'freq' => $freq,
            'q' => $q,
            'fx' => $fx,
            'from' => $from,
            'to' => $to,
            'region' => $region,
            'lossBefore' => $before,
            'lossAfter' => [] === $changes ? $before : $after,
            'after' => $changes,
            'warnings' => $warnings,
            'predicted' => $predicted,
        ];
    }

    /**
     * The allpass as the 8x8 builds it.
     */
    public static function allpass(int $type, int $freq, int $q): Biquad
    {
        return Biquad::peq($type, Scale::indexToHz($freq), 0.0, Scale::indexToQ($q));
    }

    /**
     * The region points with one side's current band taken out, so the search puts the allpass in its place.
     *
     * @param list<array{float, float, float, float, float, float, float}> $points
     *
     * @return list<array{float, float, float, float, float, float, float}>
     */
    private static function without(array $points, string $side, Section $current, int $rate): array
    {
        $result = [];
        foreach ($points as [$omega, $ar, $ai, $br, $bi, $weight]) {
            [$cr, $ci] = $current->at($omega * $rate / (2 * M_PI));
            $norm = max($cr * $cr + $ci * $ci, 1e-24);
            if ('a' === $side) {
                [$ar, $ai] = [($ar * $cr + $ai * $ci) / $norm, ($ai * $cr - $ar * $ci) / $norm];
            } else {
                [$br, $bi] = [($br * $cr + $bi * $ci) / $norm, ($bi * $cr - $br * $ci) / $norm];
            }
            $result[] = [$omega, $ar, $ai, $br, $bi, $weight, hypot($ar, $ai) + hypot($br, $bi)];
        }

        return $result;
    }

    /**
     * @param list<array{float, float, float, float, float, float, float}> $points
     */
    private static function loss(array $points, string $side, int $type, int $freq, int $q, int $rate): float
    {
        $allpass = self::allpass($type, $freq, $q);
        [$sum, $weights] = [0.0, 0.0];
        foreach ($points as [$omega, $ar, $ai, $br, $bi, $weight, $ideal]) {
            [$hr, $hi] = $allpass->at($omega * $rate / (2 * M_PI));
            if ('a' === $side) {
                [$ar, $ai] = [$ar * $hr - $ai * $hi, $ar * $hi + $ai * $hr];
            } else {
                [$br, $bi] = [$br * $hr - $bi * $hi, $br * $hi + $bi * $hr];
            }
            $sum += $weight * 20 * log10($ideal / max(hypot($ar + $br, $ai + $bi), 1e-12));
            $weights += $weight;
        }

        return $sum / $weights;
    }

    /**
     * @param array<string, mixed> $state
     * @param non-empty-list<int>  $groupA
     * @param non-empty-list<int>  $groupB
     *
     * @return list<string>
     */
    private static function crossoverWarnings(array $state, array $groupA, array $groupB): array
    {
        $low = $state['outputs'][$groupA[0] - 8]['lpf']['slope'] ?? 0;
        $high = $state['outputs'][$groupB[0] - 8]['hpf']['slope'] ?? 0;
        if (0 === $low || 0 === $high || $low === $high) {
            return [];
        }

        return [\sprintf('The low pass of the first group is %s and the high pass of the second %s. Matching crossover types set most of the phase, so match them first.', Labels::SLOPES[$low], Labels::SLOPES[$high])];
    }
}
