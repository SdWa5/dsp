<?php

namespace App\Tuning;

use App\Filter\Biquad;
use App\Protocol\Labels;
use App\Protocol\Scale;

/**
 * Tuning step 6: an allpass band on one group so that the phase of both groups matches across their crossover
 * region, where a delay matches it only near one frequency.
 *
 * Matching crossover types come first, because the HPF and LPF types set most of the phase there, so differing
 * ones get a warning. The search tries an Allpass1 (frequency) and an Allpass2 (frequency and Q) on either group,
 * two octaves around the crossing on a coarse grid, then refines the best in single device steps. The loss is the
 * sum loss of Align. An allpass that gains less than MIN_GAIN_DB is not proposed.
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
     *
     * @return array{side: 'a'|'b'|null, type: int, freq: int, q: int, fx: float, from: float, to: float, lossBefore: float, lossAfter: float, after: array<string, mixed>, warnings: list<string>}
     */
    public static function propose(ComplexResponse $a, ComplexResponse $b, array $state, array $groupA, array $groupB, int $band, int $rate = 48000): array
    {
        $warnings = self::crossoverWarnings($state, $groupA, $groupB);
        ['fx' => $fx, 'from' => $from, 'to' => $to, 'points' => $points] = Align::region($a, $b, $rate);
        $coarse = array_values(array_filter($points, static fn (int $i): bool => 0 === $i % max(1, intdiv(\count($points), self::SEARCH_POINTS)), \ARRAY_FILTER_USE_KEY));
        $before = Align::loss($points, 1, 0.0);
        $centre = Scale::hzToIndex($fx);

        $best = null;
        foreach (['a', 'b'] as $side) {
            foreach ([self::ALLPASS1, self::ALLPASS2] as $type) {
                for ($freq = max(0, $centre - 60); $freq <= min(Scale::FREQ_STEPS, $centre + 60); $freq += 4) {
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
        $after = self::loss($points, $side, $type, $freq, $q, $rate);
        do {
            $moved = false;
            foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$df, $dq]) {
                if (self::ALLPASS1 === $type && 0 !== $dq) {
                    continue;
                }
                [$f, $g] = [$freq + $df, $q + $dq];
                if ($f < 0 || $f > Scale::FREQ_STEPS || $g < 0 || $g > Scale::Q_STEPS) {
                    continue;
                }
                $loss = self::loss($points, $side, $type, $f, $g, $rate);
                if ($loss < $after - 1e-4) {
                    [$after, $freq, $q, $moved] = [$loss, $f, $g, true];
                }
            }
        } while ($moved);

        $changes = [];
        if ($before - $after >= self::MIN_GAIN_DB) {
            foreach ('a' === $side ? $groupA : $groupB as $channel) {
                $prefix = 'outputs.'.($channel - 8).'.peq.'.$band;
                $changes += [$prefix.'.type' => $type, $prefix.'.freq' => $freq, $prefix.'.q' => $q, $prefix.'.gain' => Scale::PEQ_GAIN_UNITY, $prefix.'.bypass' => false];
                $changes['outputs.'.($channel - 8).'.eq_bypass'] = false;
            }
        }

        return [
            'side' => [] === $changes ? null : $side,
            'type' => $type,
            'freq' => $freq,
            'q' => $q,
            'fx' => $fx,
            'from' => $from,
            'to' => $to,
            'lossBefore' => $before,
            'lossAfter' => [] === $changes ? $before : $after,
            'after' => $changes,
            'warnings' => $warnings,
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
