<?php

namespace App\Tuning;

use App\Measurement\Transfer;

/**
 * Tuning step 5: the delay and polarity of group B that make it sum best with group A around their crossing.
 *
 * The region spans an octave each side of fx, the highest crossing of the 1/6-octave smoothed magnitudes where both
 * responses are coherent, and holds the bins where both are coherent. The loss is the coherence-weighted mean of
 * 20·log10((|A| + |B|) / |A + s·B·e^(-jωΔ)|), 0 dB for a perfect sum. Δ runs over two periods of fx around the hint,
 * widened to always include no delay, in whole samples for both polarities s, then a parabola refines the best. Of
 * the local minima within 0.1 dB of the deepest, the one nearest the hint wins, which keeps the solution next to the
 * measured arrival instead of one period off. A pick that sums worse than no change becomes no change.
 *
 * A region given as from and to replaces the automatic one, for groups that share a band and cross several times
 * there, such as two subs: fx is then its geometric centre and only sets the delay window.
 */
final class Align
{
    private const SMOOTHING = 1 / 6;
    private const COHERENCE = 0.5;
    private const CROSSING_COHERENCE = 0.1;
    private const TIE_DB = 0.1;
    private const WINDOW_PERIODS = 2;
    /** Bounds of a given region in Hz */
    public const REGION_MIN_HZ = 20.0;
    public const REGION_MAX_HZ = 20000.0;

    /**
     * solve() on two measured transfers, with the difference of their onsets as the hint, because the strongest
     * arrival of a box can be a reflection and the search covers two periods. Null when either has no onset.
     * $from and $to give the region, see region().
     *
     * @return array{delay: float, invert: bool, fx: float, from: float, to: float, region: 'auto'|'manual', lossBefore: float, lossAfter: float}|null
     */
    public static function solveTransfers(Transfer $a, Transfer $b, ?float $from = null, ?float $to = null): ?array
    {
        if (null === $a->onset || null === $b->onset) {
            return null;
        }

        return self::solve(ComplexResponse::fromTransfer($a), ComplexResponse::fromTransfer($b), (float) ($a->onset - $b->onset), rate: $a->rate, from: $from, to: $to);
    }

    /** Sum the two ways after applying the proposed whole-sample shift and polarity to B. */
    public static function predictedSum(ComplexResponse $a, ComplexResponse $b, int $shift, bool $invert): ComplexResponse
    {
        $shifted = $b->delayed($shift);

        return $a->plus($invert ? $shifted->inverted() : $shifted);
    }

    /**
     * @param float      $hintSamples where B probably belongs relative to A, e.g. the difference of their arrivals
     * @param float|null $from        region in Hz instead of the automatic one, with $to, see region()
     *
     * @return array{delay: float, invert: bool, fx: float, from: float, to: float, region: 'auto'|'manual', lossBefore: float, lossAfter: float}
     */
    public static function solve(ComplexResponse $a, ComplexResponse $b, float $hintSamples, float $maxMs = 20.0, int $rate = 48000, ?float $from = null, ?float $to = null): array
    {
        ['fx' => $fx, 'from' => $from, 'to' => $to, 'region' => $kind, 'points' => $region] = self::region($a, $b, $rate, $from, $to);
        $limit = $maxMs * $rate / 1000;
        $period = (int) ceil($rate / $fx);
        $centre = (int) round($hintSamples);
        // WINDOW_PERIODS periods around the hint, which onsets bias by up to ca. 25 samples, and always no delay
        [$first, $last] = [min(0, $centre - self::WINDOW_PERIODS * $period), max(0, $centre + self::WINDOW_PERIODS * $period)];
        $minima = [];
        foreach ([1, -1] as $sign) {
            $losses = [];
            for ($delay = $first - 1; $delay <= $last + 1; ++$delay) {
                $losses[$delay] = self::loss($region, $sign, $delay);
            }
            for ($delay = $first; $delay <= $last; ++$delay) {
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
        // The tie rule may pick a minimum nearer the hint that sums worse than leaving the groups as they are
        $lossBefore = self::loss($region, 1, 0.0);
        if ($best[0] > $lossBefore) {
            $best = [$lossBefore, 1, 0];
        }
        [$loss, $sign, $delay] = $best;
        [$left, $right] = [self::loss($region, $sign, $delay - 1), self::loss($region, $sign, $delay + 1)];
        $curve = $left - 2 * $loss + $right;
        $offset = $curve > 0 ? max(-0.5, min(0.5, 0.5 * ($left - $right) / $curve)) : 0.0;
        $refined = $delay + $offset;
        $lossAfter = self::loss($region, $sign, $refined);
        // A loss that is not parabolic near the minimum can make the refinement worse than the whole sample
        if ($lossAfter > $loss) {
            [$refined, $lossAfter] = [(float) $delay, $loss];
        }

        return [
            'delay' => $refined,
            'invert' => -1 === $sign,
            'fx' => $fx,
            'from' => $from,
            'to' => $to,
            'region' => $kind,
            'lossBefore' => $lossBefore,
            'lossAfter' => $lossAfter,
        ];
    }

    /**
     * The crossing and the coherent bins an octave each side of it, as loss() takes them. With $from and $to the
     * region is that range instead (region "manual") and fx its geometric centre; check() refuses a bad pair.
     *
     * @return array{fx: float, from: float, to: float, region: 'auto'|'manual', points: list<array{float, float, float, float, float, float, float}>}
     */
    public static function region(ComplexResponse $a, ComplexResponse $b, int $rate = 48000, ?float $from = null, ?float $to = null): array
    {
        self::check($from, $to);
        if (null === $from || null === $to) {
            $fx = self::crossing($a, $b);
            [$from, $to, $kind] = [$fx / 2, $fx * 2, 'auto'];
        } else {
            [$fx, $kind] = [sqrt($from * $to), 'manual'];
        }
        $points = [];
        foreach ($a->freqs as $k => $hz) {
            $weight = min($a->coherence[$k], $b->coherence[$k]);
            if ($hz >= $from && $hz <= $to && $weight >= self::COHERENCE) {
                $points[] = [2 * M_PI * $hz / $rate, $a->re[$k], $a->im[$k], $b->re[$k], $b->im[$k], $weight, hypot($a->re[$k], $a->im[$k]) + hypot($b->re[$k], $b->im[$k])];
            }
        }
        if (\count($points) < 8) {
            $where = 'auto' === $kind ? \sprintf('around the crossing at %.0f Hz', $fx) : \sprintf('in the region from %.0f to %.0f Hz', $from, $to);

            throw new \RuntimeException(\sprintf('Too few coherent points %s. Measure louder or closer%s.', $where, 'auto' === $kind ? '' : ', or widen the region'));
        }

        return ['fx' => $fx, 'from' => $from, 'to' => $to, 'region' => $kind, 'points' => $points];
    }

    /**
     * Refuses a given region before any sound: only one bound, a bound outside REGION_MIN_HZ..REGION_MAX_HZ, or less
     * than an octave. No bound at all asks for the automatic region and passes.
     */
    public static function check(?float $from, ?float $to): void
    {
        if (null === $from && null === $to) {
            return;
        }
        if (null === $from || null === $to) {
            throw new \InvalidArgumentException('A region needs both from and to, or neither for the automatic one.');
        }
        foreach ([$from, $to] as $hz) {
            if (!is_finite($hz) || $hz < self::REGION_MIN_HZ || $hz > self::REGION_MAX_HZ) {
                throw new \InvalidArgumentException(\sprintf('The region must lie within %.0f to %.0f Hz, got %g to %g Hz.', self::REGION_MIN_HZ, self::REGION_MAX_HZ, $from, $to));
            }
        }
        if ($to / $from < 2) {
            throw new \InvalidArgumentException(\sprintf('The region must span at least an octave (to at least twice from), got %g to %g Hz.', $from, $to));
        }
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
     * The crossing of the smoothed magnitudes with the highest level, among those where the mean raw coherence of
     * both responses over the smoothing band reaches CROSSING_COHERENCE, so that noise outside the band of the
     * microphone never counts as a crossing. A single bin is too noisy for this: at real crossings of session B
     * single bins read 0 to 0.9. The lower band mean was 0.22 to 0.68 at 22 real crossings and 0.03 to 0.04 at 16
     * noise crossings, so the threshold sits between them.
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
                if ($height > $level && self::bandCoherence($a, $b, $crossing) >= self::CROSSING_COHERENCE) {
                    [$best, $level] = [$crossing, $height];
                }
            }
            $previous = [$hz, $difference];
        }
        if (null === $best) {
            throw new \RuntimeException('The two groups do not cross where both are coherent, so there is no region to align them in.');
        }

        return $best;
    }

    /**
     * The lower of the two mean raw coherences over the smoothing band around hz, 0 for a band without bins.
     */
    private static function bandCoherence(ComplexResponse $a, ComplexResponse $b, float $hz): float
    {
        [$from, $to] = [$hz * 2 ** (-self::SMOOTHING / 2), $hz * 2 ** (self::SMOOTHING / 2)];
        [$sumA, $sumB, $count] = [0.0, 0.0, 0];
        foreach ($a->freqs as $k => $f) {
            if ($f > $to) {
                break;
            }
            if ($f >= $from) {
                $sumA += $a->coherence[$k];
                $sumB += $b->coherence[$k];
                ++$count;
            }
        }

        return 0 === $count ? 0.0 : min($sumA, $sumB) / $count;
    }
}
