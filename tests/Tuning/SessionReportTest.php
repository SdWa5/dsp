<?php

namespace App\Tests\Tuning;

use App\Tuning\SessionReport;
use PHPUnit\Framework\TestCase;

final class SessionReportTest extends TestCase
{
    public function testFlatPointsStayFlat(): void
    {
        foreach (SessionReport::smoothed(self::shot(static fn (int $i): float => 0.0)) as [, $db]) {
            self::assertEqualsWithDelta(0.0, $db, 1e-9);
        }
    }

    public function testOnePeakIsPowerAveragedOverFivePoints(): void
    {
        $peak = 300;
        $smoothed = SessionReport::smoothed(self::shot(static fn (int $i): float => $i === $peak ? 10.0 : 0.0));
        $x = log10(self::hz($peak));
        $at = array_values(array_filter($smoothed, static fn (array $p): bool => abs($p[0] - $x) < 1e-9));

        self::assertCount(1, $at);
        self::assertEqualsWithDelta(10 * log10((4 + 10) / 5), $at[0][1], 1e-9);
        self::assertEqualsWithDelta(4.47, $at[0][1], 0.01);

        $neighbour = log10(self::hz($peak + 3));
        $outside = array_values(array_filter($smoothed, static fn (array $p): bool => abs($p[0] - $neighbour) < 1e-9));
        self::assertEqualsWithDelta(0.0, $outside[0][1], 1e-9);
    }

    public function testKeepsOnlyOneToEightKilohertz(): void
    {
        $smoothed = SessionReport::smoothed(self::shot(static fn (int $i): float => 0.0));
        $xs = array_column($smoothed, 0);
        self::assertNotEmpty($xs);

        self::assertGreaterThanOrEqual(log10(990), min($xs));
        self::assertLessThanOrEqual(log10(8080), max($xs));
        self::assertCount(145, $smoothed);
    }

    public function testShotWithoutPointsFallsBackToBands(): void
    {
        $bands = [];
        foreach ([800, 1000, 1250, 1600, 2000, 2500, 3150, 4000, 5000, 6300, 8000, 10000] as $hz) {
            $bands[] = ['hz' => (float) $hz, 'label' => (string) $hz, 'db' => -1.0];
        }

        $smoothed = SessionReport::smoothed(['transfer' => ['bands' => $bands]]);

        self::assertCount(10, $smoothed);
        self::assertSame([log10(1000), -1.0], $smoothed[0]);
    }

    public function testDeviationIsMeanPlusMinusSampleStandardDeviation(): void
    {
        $band = SessionReport::deviation([
            [[3.0, 1.0], [3.1, 2.0]],
            [[3.0, 2.0], [3.1, 2.0]],
            [[3.0, 3.0], [3.1, 2.0]],
        ]);

        self::assertEqualsWithDelta([[3.0, 1.0, 3.0, 2.0], [3.1, 2.0, 2.0, 2.0]], $band, 1e-9);
    }

    public function testCoherenceBandFollowsBendatAndPiersol(): void
    {
        // γ² 0.64, |γ| 0.8, 25 segments: normalised error √2 · 0.36 / (0.8 · 5) = 0.1273, absolute 0.0815
        [$low, $high] = SessionReport::coherenceBand(0.64, 25);

        self::assertEqualsWithDelta(0.64 - 0.64 * M_SQRT2 * 0.36 / 4.0, $low, 1e-9);
        self::assertEqualsWithDelta(0.64 + 0.64 * M_SQRT2 * 0.36 / 4.0, $high, 1e-9);
        self::assertSame([1.0, 1.0], SessionReport::coherenceBand(1.0, 25));
        self::assertSame([0.0, 1.0], SessionReport::coherenceBand(0.5, 0));
    }

    public function testAveragedTakesThePlainMeanOverOneTwelfthOctave(): void
    {
        $points = [];
        for ($i = 0; $i < 20; ++$i) {
            $points[] = [log10(1000 * 2 ** ($i / 48)), 10 === $i ? 5.0 : 0.0];
        }

        $averaged = SessionReport::averaged($points);

        self::assertEqualsWithDelta(1.0, $averaged[10][1], 1e-9);
        self::assertEqualsWithDelta(1.0, $averaged[8][1], 1e-9);
        self::assertEqualsWithDelta(0.0, $averaged[7][1], 1e-9);
        self::assertSame(array_column($points, 0), array_column($averaged, 0));
    }

    public function testMeanAndSampleSigma(): void
    {
        [$mean, $sigma] = SessionReport::meanAndSigma([2.0, 4.0, 4.0, 4.0, 5.0, 5.0, 7.0, 9.0]);

        self::assertEqualsWithDelta(5.0, $mean, 1e-9);
        self::assertEqualsWithDelta(sqrt(32 / 7), $sigma, 1e-9);
        self::assertSame([3.0, 0.0], SessionReport::meanAndSigma([3.0]));
    }

    public function testPredictionHalfWidth(): void
    {
        // t(4 degrees of freedom) 2.776 · s 1.58114 · √(1 + 1/5)
        self::assertEqualsWithDelta(4.8083, SessionReport::predictionHalfWidth([1.0, 2.0, 3.0, 4.0, 5.0]), 1e-3);
        self::assertNull(SessionReport::predictionHalfWidth([3.0]));
    }

    public function testSetupNamesTheExcitation(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-setup-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $take = ['rig' => 'laptop', 'level' => -20, 'periods' => 3, 'rate' => 48000, 'seed' => 1, 'shots' => []];
        $files = [
            $dir.'/full-1.json' => $take,
            $dir.'/full-2.json' => $take,
            $dir.'/quiet.json' => ['level' => -26] + $take,
        ];

        try {
            foreach ($files as $path => $data) {
                file_put_contents($path, json_encode($data, \JSON_THROW_ON_ERROR));
            }
            $setup = (new SessionReport([$dir]))->setup();
        } finally {
            array_map('unlink', array_keys($files));
            rmdir($dir);
        }

        self::assertSame('Every take played periodic pink noise (65536-sample period, 1.37 s, seed 1) at −20 dBFS RMS, quiet at −26 dBFS; 3 periods analysed per shot at 48 kHz.', $setup);
    }

    public function testRepeatabilityFailsAboveHalfADecibel(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-a2-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $fixtures = \dirname(__DIR__).'/fixtures/home-bose';
        copy("$fixtures/a2-full-1.json", "$dir/a2-full-1.json");
        $take = json_decode((string) file_get_contents("$fixtures/a2-full-2.json"), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($take['shots'][0]['transfer']['bands'] as $i => $band) {
            if ('1.6kHz' === $band['label']) {
                $take['shots'][0]['transfer']['bands'][$i]['db'] += 0.6;
            }
        }
        file_put_contents("$dir/a2-full-2.json", json_encode($take, \JSON_THROW_ON_ERROR));

        try {
            $result = (new SessionReport([$dir]))->sections()[0]['result'];
        } finally {
            array_map('unlink', glob("$dir/*.json") ?: []);
            rmdir($dir);
        }

        self::assertIsString($result);
        self::assertStringContainsString('the 2 takes', $result);
        self::assertStringContainsString(': fail at 1.6kHz,', $result);
    }

    /**
     * A shot on the 1/48-octave grid from ca. 20 Hz to 20 kHz, dB by point index.
     *
     * @param \Closure(int): float $db
     *
     * @return array{points: list<array{float, float, float, float}>}
     */
    private static function shot(\Closure $db): array
    {
        $points = [];
        for ($i = 0; $i < 480; ++$i) {
            $points[] = [self::hz($i), $db($i), 0.0, 1.0];
        }

        return ['points' => $points];
    }

    private static function hz(int $i): float
    {
        return 19.6875 * 2 ** ($i / 48);
    }
}
