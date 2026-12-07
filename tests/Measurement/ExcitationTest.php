<?php

namespace App\Tests\Measurement;

use App\Measurement\Excitation;
use App\Measurement\Fft;
use App\Measurement\Levels;
use PHPUnit\Framework\TestCase;

final class ExcitationTest extends TestCase
{
    public function testThePeriodHasItsLevelAndLittleEnergyOutsideTheBand(): void
    {
        $period = Excitation::pinkPeriod(3, -20.0, 16384);
        self::assertCount(16384, $period);
        self::assertEqualsWithDelta(-20.0, Levels::of($period)->rms, 0.01);

        $power = (new Fft(16384))->power($period);
        $resolution = 48000 / 16384;
        $below = array_sum(\array_slice($power, 0, (int) floor(18 / $resolution) + 1));
        self::assertLessThan(1e-3 * array_sum($power), $below);
        self::assertGreaterThan(0.0, $power[(int) round(22000 / $resolution)]);
    }

    public function testTilesWrapAtThePeriodSeam(): void
    {
        $period = Excitation::pinkPeriod(1, -20.0, 1024);
        $tiled = Excitation::tile($period, 3000, 1000);
        self::assertSame($period[1000], $tiled[0]);
        self::assertSame($period[1023], $tiled[23]);
        self::assertSame($period[0], $tiled[24]);
        self::assertSame($period[0], $tiled[24 + 1024]);
        self::assertSame(Excitation::pinkPeriod(1, -20.0, 1024), $period);
    }
}
