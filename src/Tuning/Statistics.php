<?php

namespace App\Tuning;

/**
 * Statistics of repeated takes: mean and sample standard deviation, the ±1 SD band per point, 1/12-octave
 * averaging, the random error band of γ² and the 95 % prediction band of one more value. Shared by the session
 * report and the tuning core.
 */
final class Statistics
{
    /** Two-sided 95 % quantiles of Student's t by degrees of freedom; more than 9 use the last (conservative) */
    private const T95 = [1 => 12.706, 2 => 4.303, 3 => 3.182, 4 => 2.776, 5 => 2.571, 6 => 2.447, 7 => 2.365, 8 => 2.306, 9 => 2.262];

    /**
     * Plain average of each value with every value within half of 1/$perOctave octave of it, for dB differences
     * such as a spread or a deviation, where a power average would weight the large ones.
     *
     * @param list<array{float, float}> $points as [log10(Hz), value]
     *
     * @return list<array{float, float}>
     */
    public static function averaged(array $points, int $perOctave = 12): array
    {
        $half = log10(2) / (2 * $perOctave) + 1e-9;
        $averaged = [];
        foreach ($points as [$x]) {
            $window = array_column(array_filter($points, static fn (array $p): bool => abs($p[0] - $x) <= $half), 1);
            $averaged[] = [$x, array_sum($window) / \count($window)];
        }

        return $averaged;
    }

    /**
     * Mean ± one sample standard deviation per point over several lines on one x grid.
     *
     * @param list<list<array{float, float}>> $lines points as [x, value], same x in every line
     *
     * @return list<array{float, float, float, float}> [x, mean − sd, mean + sd, mean]
     */
    public static function deviation(array $lines): array
    {
        $band = [];
        foreach ($lines[0] ?? [] as $i => [$x]) {
            [$mean, $sd] = self::meanAndSigma(array_map(static fn (array $line): float => $line[$i][1], $lines));
            $band[] = [$x, $mean - $sd, $mean + $sd, $mean];
        }

        return $band;
    }

    /**
     * The coherence ± its random error after Bendat & Piersol (Random Data): the normalised error of an
     * estimate from $segments averaged segments is √2 (1 − γ²) / (|γ| √n), so the absolute error is γ² times that.
     * Clipped to 0 to 1; without segments or coherence the band spans the whole range.
     *
     * @return array{float, float} low and high edge
     */
    public static function coherenceBand(float $coherence, int $segments): array
    {
        if ($segments < 1 || $coherence <= 0.0) {
            return [0.0, 1.0];
        }
        $error = $coherence * M_SQRT2 * (1.0 - $coherence) / (sqrt($coherence) * sqrt($segments));

        return [max(0.0, $coherence - $error), min(1.0, $coherence + $error)];
    }

    /**
     * Mean and sample standard deviation s (n − 1), s 0 for a single value.
     *
     * @param non-empty-list<float> $values
     *
     * @return array{float, float}
     */
    public static function meanAndSigma(array $values): array
    {
        $n = \count($values);
        $mean = array_sum($values) / $n;
        if (1 === $n) {
            return [$mean, 0.0];
        }
        $squares = array_sum(array_map(static fn (float $v): float => ($v - $mean) ** 2, $values));

        return [$mean, sqrt($squares / ($n - 1))];
    }

    /**
     * Half width of the 95 % prediction band of one more value, t · s · √(1 + 1/n), with t from T95 for n − 1
     * degrees of freedom; null for fewer than two values.
     *
     * @param list<float> $values
     */
    public static function predictionHalfWidth(array $values): ?float
    {
        $n = \count($values);
        if ($n < 2) {
            return null;
        }
        [, $s] = self::meanAndSigma($values);

        return (self::T95[$n - 1] ?? self::T95[9]) * $s * sqrt(1 + 1 / $n);
    }
}
