<?php

namespace App\Tests\Event;

use App\Event\BandLevels;
use App\Measurement\Calibration;
use App\Tests\Support\BandTake;
use PHPUnit\Framework\TestCase;

/**
 * The data and values of tools/event/test-band-levels.py.
 */
final class BandLevelsTest extends TestCase
{
    private const CALIBRATION = "* match of IN2\n# hz db\n\n100 2.0\n1000 -1.0 0.3\n";

    public function testACalibrationIsLinearOverLogFrequencyAndFlatBeyondItsEnds(): void
    {
        $curve = Calibration::parse(self::CALIBRATION);

        self::assertSame([2.0, -1.0], [$curve->at(50), $curve->at(2000)]);
        self::assertEqualsWithDelta(0.5, $curve->at(10 ** 2.5), 1e-6);
    }

    public function testThePowerMeanWithTheCalibrationOnlyWhereATakeHadNone(): void
    {
        $calibrations = [2 => Calibration::parse(self::CALIBRATION)];
        $levels = self::mix();

        self::assertSame([1, 2], array_keys($levels), 'the reference input is left out');
        self::assertSame('1kHz', $levels[1]['1000']['label']);
        self::assertEqualsWithDelta(10 * log10((0.1 + 0.01) / 2), $levels[1]['1000']['db'], 1e-6);
        self::assertEqualsWithDelta(10.0, $levels[1]['1000']['spread'], 1e-6);
        self::assertEqualsWithDelta(-10.0, $levels[1]['5011.9']['db'], 1e-6, 'a band without dB is left out');
        self::assertEqualsWithDelta(-16.0, $levels[2]['100']['db'], 1e-6);
        self::assertEqualsWithDelta(-15.0, $levels[2]['1995.3']['db'], 1e-6);

        $applied = BandLevels::of([BandTake::of([1 => BandTake::flat(-10), 2 => BandTake::flat(-14)], 'match-r1-in2.txt')], $calibrations);
        self::assertEqualsWithDelta(-14.0, $applied[2]['100']['db'], 1e-6, 'no second calibration');
    }

    public function testEveryMicIsRelativeToItsReferenceRange(): void
    {
        $levels = self::mix();
        $mean = ($levels[1]['1000']['db'] + $levels[1]['1995.3']['db'] + $levels[1]['3981.1']['db']) / 3;

        $relative = BandLevels::relative($levels);
        self::assertEqualsWithDelta(-10.0 - $mean, $relative[1]['100']['db'], 1e-6);
        self::assertEqualsWithDelta(0.0, $relative[2]['3981.1']['db'], 1e-6);
        self::assertSame($levels[1]['1000']['spread'], $relative[1]['1000']['spread']);

        $tops = array_map(static fn (array $bands): array => array_map(static fn (array $band): array => ['db' => $band['db'] + 6] + $band, $bands), $levels);
        self::assertEqualsWithDelta(-10.0 - $mean - 6, BandLevels::relative($levels, $tops)[1]['100']['db'], 1e-6);

        $this->expectExceptionMessage('IN1 has no band from 200 to 300 Hz.');
        BandLevels::relative($levels, null, 200, 300);
    }

    public function testNominalLimitsKeepTheirBand(): void
    {
        self::assertSame(
            [true, false, true, false, false],
            [BandLevels::within(3981.1, 1000, 4000), BandLevels::within(5011.9, 1000, 4000), BandLevels::within(39.8, 40, 125), BandLevels::within(158.5, 40, 125), BandLevels::within(794.3, 1000, 4000)],
        );
    }

    /**
     * @return array<int, array<array-key, array{hz: float, label: string, db: float, spread: float}>>
     */
    private static function mix(): array
    {
        return BandLevels::of([
            BandTake::of([1 => BandTake::flat(-10), 2 => BandTake::flat(-16, ['100' => -14])]),
            BandTake::of([1 => BandTake::flat(-10, ['1000' => -20, '5011.9' => null]), 2 => BandTake::flat(-16, ['100' => -14])]),
        ], [2 => Calibration::parse(self::CALIBRATION)]);
    }
}
