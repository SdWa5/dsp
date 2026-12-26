<?php

namespace App\Tests\Tuning;

use App\Docs\FieldCurves;
use App\Tests\Support\RewExport;
use App\Tuning\ComplexResponse;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The tuning predictor against Sepp's REW measurements of the Tecnare tops and subs, 2026-11-27 and 28: the
 * complex sum of solo measurements against the measurement of the ways playing together. The data is third-party
 * and stays out of the repository, so the test runs only with SDWA5_DSP_REW_DIR pointing at the "Measurements"
 * folder (docs/measurements.md, field measurement).
 */
#[Group('local-data')]
final class RewValidationTest extends TestCase
{
    /** Points above the peak minus this, 1/6-octave smoothed */
    private const RANGE_DB = 30.0;

    private static function directory(): string
    {
        $directory = getenv('SDWA5_DSP_REW_DIR');
        if (!\is_string($directory) || !is_dir($directory)) {
            self::markTestSkipped('Set SDWA5_DSP_REW_DIR to the Measurements folder of the REW data.');
        }

        return $directory;
    }

    private static function file(string $folder, string $name): string
    {
        $files = glob(self::directory().'/'.$folder.'/1 *'.$name.' Nov 2*.txt') ?: [];
        self::assertCount(1, $files, $name);

        return $files[0];
    }

    private static function load(string $name): ComplexResponse
    {
        return RewExport::response(self::file('Frequenzgang_und_Phase', $name));
    }

    /**
     * Largest and mean deviation of the predicted from the measured smoothed magnitude between $low and $high.
     *
     * @return array{float, float}
     */
    private static function deviation(ComplexResponse $predicted, ComplexResponse $measured, float $low, float $high): array
    {
        $p = $predicted->smoothed(1 / 6);
        $m = $measured->smoothed(1 / 6);
        self::assertNotEmpty($m->db);
        $peak = max($m->db);
        $deviations = [];
        foreach ($m->freqs as $i => $hz) {
            if ($hz >= $low && $hz <= $high && $m->db[$i] > $peak - self::RANGE_DB) {
                $deviations[] = $p->at($hz) - $m->db[$i];
            }
        }
        self::assertNotEmpty($deviations);

        return [max(array_map(abs(...), $deviations)), array_sum($deviations) / \count($deviations)];
    }

    public function testTheExportPhaseHoldsTheDelayToTheLoopback(): void
    {
        $impulse = RewExport::impulse(self::file('Impulsantworten', '11_L_Normal'));
        $points = RewExport::frequency(self::file('Frequenzgang_und_Phase', '11_L_Normal'));
        $step = $points[1][0] - $points[0][0];
        foreach ([200.0, 1000.0, 3000.0, 8000.0] as $target) {
            [$hz, , $exported] = $points[(int) round(($target - $points[0][0]) / $step)];
            [$re, $im] = [0.0, 0.0];
            foreach ($impulse['samples'] as $n => $h) {
                // Time zero of the impulse response is the loopback
                $angle = -2 * M_PI * $hz * ($impulse['start'] + $n / $impulse['rate']);
                $re += $h * cos($angle);
                $im += $h * sin($angle);
            }
            $difference = fmod(rad2deg(atan2($im, $re)) - $exported + 540.0, 360.0) - 180.0;
            self::assertEqualsWithDelta(0.0, $difference, 2.0, $hz.' Hz');
        }
    }

    public function testTheWaysAddUpToTheTop(): void
    {
        // The way exports cover 20 Hz to 5 kHz and 500 Hz to 20 kHz, so the sums are compared where both exist
        self::assertLessThan(1.5, self::deviation(self::load('02_OUT1_R12')->plus(self::load('03_OUT2_RHF')), self::load('06_RightTop'), 500, 5000)[0]);
        self::assertLessThan(1.5, self::deviation(self::load('04_OUT3_L12')->plus(self::load('05_OUT4_LHF')), self::load('07_LeftTop'), 500, 5000)[0]);
    }

    public function testAnInvertedHighWayIsPredicted(): void
    {
        $difference = self::load('04_OUT3_L12')->plus(self::load('05_OUT4_LHF')->inverted());
        self::assertLessThan(1.5, self::deviation($difference, self::load('12_L_HFinv'), 500, 5000)[0]);
        self::assertGreaterThan(3.0, self::deviation(self::load('11_L_Normal'), self::load('12_L_HFinv'), 500, 5000)[0]);
    }

    public function testDelayingTheTopsRaisesTheSubBand(): void
    {
        $tops = self::load('FP14000_34_C0_R')->plus(self::load('FP14000_35_C0_L'));
        $sub = self::load('FP14000_36_C0_SUB');
        $band = static fn (ComplexResponse $r): float => $r->smoothed(1 / 6)->mean(70, 115);
        $predicted = $band($tops->delayed(6.5 * 48)->plus($sub)) - $band($tops->plus($sub));
        $measured = $band(self::load('43_SYS_6P5MS')) - $band(self::load('42_SYS_0MS'));

        // The solos sum about 4.7 dB below the system takes (another level or EQ state), so only the change counts
        self::assertGreaterThan(0.5, $predicted);
        self::assertEqualsWithDelta($measured, $predicted, 1.0);
    }

    public function testThePartsOfTheFinalStateAddUpToIt(): void
    {
        $parts = self::load('FP14000_36_C0_SUB')->plus(self::load('45_EQ_L'))->plus(self::load('44_EQ_R'));
        $off = $parts->smoothed(1 / 3)->minus(self::load('46_SYS_FINAL')->smoothed(1 / 3));
        foreach ($off->freqs as $i => $hz) {
            if ($hz >= 31.5 && $hz <= 16000) {
                self::assertEqualsWithDelta(0.0, $off->db[$i], .6, "$hz Hz");
            }
        }
    }

    public function testTheDrawnCurvesComeFromTheTakes(): void
    {
        $final = self::load('46_SYS_FINAL')->smoothed(1 / 3);
        $names = [36 => 'FP14000_36_C0_SUB', 45 => '45_EQ_L', 44 => '44_EQ_R', 46 => '46_SYS_FINAL'];
        foreach (FieldCurves::LEVELS as $take => $points) {
            $levels = self::load($names[$take])->smoothed(1 / 3);
            foreach ($points as [$hz, $db]) {
                self::assertEqualsWithDelta($levels->at($hz) - $final->mean(200, 10000), $db, .051, "take $take at $hz Hz");
            }
        }

        $pairs = [50 => ['50_M30_D00', '49_M30_D65'], 42 => ['42_SYS_0MS', '43_SYS_6P5MS'], 48 => ['48_P30_D00', '47_P30_D65']];
        foreach (FieldCurves::DELAY as $take => $points) {
            [$without, $with] = array_map(static fn (string $name) => self::load($name)->smoothed(1 / 6), $pairs[$take]);
            foreach ($points as [$hz, $db]) {
                self::assertEqualsWithDelta($with->at($hz) - $without->at($hz), $db, .051, "take $take at $hz Hz");
            }
        }
    }
}
