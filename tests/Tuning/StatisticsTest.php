<?php

namespace App\Tests\Tuning;

use App\Tuning\Statistics;
use PHPUnit\Framework\TestCase;

/**
 * Statistics: band, averaging, coherence error band, mean and s, prediction half width.
 */
final class StatisticsTest extends TestCase
{
    public function testDeviationIsMeanPlusMinusSampleStandardDeviation(): void
    {
        $band = Statistics::deviation([
            [[3.0, 1.0], [3.1, 2.0]],
            [[3.0, 2.0], [3.1, 2.0]],
            [[3.0, 3.0], [3.1, 2.0]],
        ]);

        self::assertEqualsWithDelta([[3.0, 1.0, 3.0, 2.0], [3.1, 2.0, 2.0, 2.0]], $band, 1e-9);
    }

    public function testCoherenceBandFollowsBendatAndPiersol(): void
    {
        // γ² 0.64, |γ| 0.8, 25 segments: normalised error √2 · 0.36 / (0.8 · 5) = 0.1273, absolute 0.0815
        [$low, $high] = Statistics::coherenceBand(0.64, 25);

        self::assertEqualsWithDelta(0.64 - 0.64 * M_SQRT2 * 0.36 / 4.0, $low, 1e-9);
        self::assertEqualsWithDelta(0.64 + 0.64 * M_SQRT2 * 0.36 / 4.0, $high, 1e-9);
        self::assertSame([1.0, 1.0], Statistics::coherenceBand(1.0, 25));
        self::assertSame([0.0, 1.0], Statistics::coherenceBand(0.5, 0));
    }

    public function testAveragedTakesThePlainMeanOverOneTwelfthOctave(): void
    {
        $points = [];
        for ($i = 0; $i < 20; ++$i) {
            $points[] = [log10(1000 * 2 ** ($i / 48)), 10 === $i ? 5.0 : 0.0];
        }

        $averaged = Statistics::averaged($points);

        self::assertEqualsWithDelta(1.0, $averaged[10][1], 1e-9);
        self::assertEqualsWithDelta(1.0, $averaged[8][1], 1e-9);
        self::assertEqualsWithDelta(0.0, $averaged[7][1], 1e-9);
        self::assertSame(array_column($points, 0), array_column($averaged, 0));
    }

    public function testMeanAndSampleSigma(): void
    {
        [$mean, $sigma] = Statistics::meanAndSigma([2.0, 4.0, 4.0, 4.0, 5.0, 5.0, 7.0, 9.0]);

        self::assertEqualsWithDelta(5.0, $mean, 1e-9);
        self::assertEqualsWithDelta(sqrt(32 / 7), $sigma, 1e-9);
        self::assertSame([3.0, 0.0], Statistics::meanAndSigma([3.0]));
    }

    public function testPredictionHalfWidth(): void
    {
        // t(4 degrees of freedom) 2.776 · s 1.58114 · √(1 + 1/5)
        self::assertEqualsWithDelta(4.8083, Statistics::predictionHalfWidth([1.0, 2.0, 3.0, 4.0, 5.0]), 1e-3);
        self::assertNull(Statistics::predictionHalfWidth([3.0]));
    }
}
