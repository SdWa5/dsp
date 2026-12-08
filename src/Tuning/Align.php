<?php

namespace App\Tuning;

use App\Measurement\Transfer;

/**
 * Tuning step 5: the delay and polarity of group B that make it sum best with group A around their crossing.
 *
 * The region spans an octave each side of the crossing fx of the 1/6-octave smoothed magnitudes, on the bins
 * where both responses are coherent. The loss is the coherence-weighted mean of
 * 20·log10((|A| + |B|) / |A + s·B·e^(-jωΔ)|), 0 dB for a perfect sum. Δ runs over one period of fx around the hint
 * in whole samples for both polarities s, then a parabola refines the best. Of the local minima within 0.1 dB of
 * the deepest, the one nearest the hint wins, which keeps the solution next to the measured arrival instead of one
 * period off.
 */
final class Align
{
    private const SMOOTHING = 1 / 6;
    private const COHERENCE = 0.5;
    private const TIE_DB = 0.1;

    /**
     * solve() on two measured transfers, with the difference of their onsets as the hint, because the strongest
     * arrival of a box can be a reflection and the search covers one period. Null when either has no onset.
     *
     * @return array{delay: float, invert: bool, fx: float, from: float, to: float, lossBefore: float, lossAfter: float}|null
     */
    public static function solveTransfers(Transfer $a, Transfer $b): ?array
    {
        if (null === $a->onset || null === $b->onset) {
            return null;
        }

        return self::solve(ComplexResponse::fromTransfer($a), ComplexResponse::fromTransfer($b), (float) ($a->onset - $b->onset), rate: $a->rate);
    }

    /**
     * @param float $hintSamples where B probably belongs relative to A, e.g. the difference of their arrivals
     *
     * @return array{delay: float, invert: bool, fx: float, from: float, to: float, lossBefore: float, lossAfter: float}
     */
    public static function solve(ComplexResponse $a, ComplexResponse $b, float $hintSamples, float $maxMs = 20.0, int $rate = 48000): array
    {
        ['fx' => $fx, 'from' => $from, 'to' => $to, 'points' => $region] = self::region($a, $b, $rate);
        $limit = $maxMs * $rate / 1000;
        $period = (int) ceil($rate / $fx);
        $centre = (int) round($hintSamples);
        $minima = [];
        foreach ([1, -1] as $sign) {
            $losses = [];
            for ($delay = $centre - $period - 1; $delay <= $centre + $period + 1; ++$delay) {
                $losses[$delay] = self::loss($region, $sign, $delay);
            }
            for ($delay = $centre - $period; $delay <= $centre + $period; ++$delay) {
                if (abs($delay) <= $limit && $losses[$delay] <= $losses[$delay - 1] && $losses[$delay] <= $losses[$delay + 1]) {
                    $minima[] = [$losses[$delay], $sign, $delay];
                }
            }
        }
        if ([] === $minima) {
            throw new \RuntimeException(\sprintf('No delay within %s ms aligns the groups.', $maxMs));
        }
        // The deepest minimum, or among minima within TIE_DB of it the one nearest the hint
        $deepest = min(array_column($minima, 0));
        $best = null;
        foreach ($minima as $minimum) {
            if ($minimum[0] <= $deepest + self::TIE_DB && (null === $best || abs($minimum[2] - $hintSamples) < abs($best[2] - $hintSamples))) {
                $best = $minimum;
            }
        }
        \assert(null !== $best);
        [$loss, $sign, $delay] = $best;
        [$left, $right] = [self::loss($region, $sign, $delay - 1), self::loss($region, $sign, $delay + 1)];
        $curve = $left - 2 * $loss + $right;
        $offset = $curve > 0 ? max(-0.5, min(0.5, 0.5 * ($left - $right) / $curve)) : 0.0;
        $refined = $delay + $offset;

        return [
            'delay' => $refined,
            'invert' => -1 === $sign,
            'fx' => $fx,
            'from' => $from,
            'to' => $to,
            'lossBefore' => self::loss($region, 1, 0.0),
            'lossAfter' => self::loss($region, $sign, $refined),
        ];
    }

    /**
     * The crossing and the coherent bins an octave each side of it, as loss() takes them.
     *
     * @return array{fx: float, from: float, to: float, points: list<array{float, float, float, float, float, float, float}>}
     */
    public static function region(ComplexResponse $a, ComplexResponse $b, int $rate = 48000): array
    {
        $fx = self::crossing($a, $b);
        [$from, $to] = [$fx / 2, $fx * 2];
        $points = [];
        foreach ($a->freqs as $k => $hz) {
            $weight = min($a->coherence[$k], $b->coherence[$k]);
            if ($hz >= $from && $hz <= $to && $weight >= self::COHERENCE) {
                $points[] = [2 * M_PI * $hz / $rate, $a->re[$k], $a->im[$k], $b->re[$k], $b->im[$k], $weight, hypot($a->re[$k], $a->im[$k]) + hypot($b->re[$k], $b->im[$k])];
            }
        }
        if (\count($points) < 8) {
            throw new \RuntimeException(\sprintf('Too few coherent points around the crossing at %.0f Hz. Measure louder or closer.', $fx));
        }

        return ['fx' => $fx, 'from' => $from, 'to' => $to, 'points' => $points];
    }

    /**
     * The coherence-weighted mean sum loss in dB.
     *
     * @param list<array{float, float, float, float, float, float, float}> $region ω, A, B, weight, |A|+|B|
     */
    public static function loss(array $region, int $sign, float $delay): float
    {
        [$sum, $weights] = [0.0, 0.0];
        foreach ($region as [$omega, $ar, $ai, $br, $bi, $weight, $ideal]) {
            $angle = -$omega * $delay;
            [$c, $s] = [cos($angle), sin($angle)];
            $re = $ar + $sign * ($br * $c - $bi * $s);
            $im = $ai + $sign * ($br * $s + $bi * $c);
            $sum += $weight * 20 * log10($ideal / max(hypot($re, $im), 1e-12));
            $weights += $weight;
        }

        return $sum / $weights;
    }

    /**
     * The crossing of the smoothed magnitudes with the highest level.
     */
    public static function crossing(ComplexResponse $a, ComplexResponse $b): float
    {
        $sa = $a->smoothed(self::SMOOTHING);
        $sb = $b->smoothed(self::SMOOTHING);
        [$best, $level] = [null, -INF];
        $previous = null;
        foreach ($sa->freqs as $i => $hz) {
            $difference = $sa->db[$i] - $sb->at($hz);
            if (null !== $previous && ($previous[1] > 0) !== ($difference > 0)) {
                // Linear interpolation of the zero in log frequency
                $fraction = $previous[1] / ($previous[1] - $difference);
                $crossing = exp(log($previous[0]) + $fraction * (log($hz) - log($previous[0])));
                $height = min($sa->db[$i], $sb->at($hz));
                if ($height > $level) {
                    [$best, $level] = [$crossing, $height];
                }
            }
            $previous = [$hz, $difference];
        }
        if (null === $best) {
            throw new \RuntimeException('The two groups do not cross, so there is no region to align them in.');
        }

        return $best;
    }
}
