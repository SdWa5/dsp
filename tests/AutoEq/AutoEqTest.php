<?php

namespace App\Tests\AutoEq;

use App\AutoEq\AutoEq;
use PHPUnit\Framework\TestCase;

/**
 * The bands the auto EQ owns: active pass and allpass bands stay as they are.
 */
final class AutoEqTest extends TestCase
{
    /**
     * Out1 with a High Pass in band 2 and a bypassed Allpass1 in band 3, Out2 all peaks.
     *
     * @return array<string, mixed>
     */
    private static function state(): array
    {
        $peak = ['gain' => 120, 'freq' => 100, 'q' => 25, 'type' => 0, 'bypass' => true];
        $out1 = array_fill(0, 7, $peak);
        $out1[1] = ['type' => 4, 'bypass' => false] + $peak;
        $out1[2] = ['type' => 5, 'bypass' => true] + $peak;

        return ['outputs' => [['peq' => $out1, 'comp' => ['ratio' => 15]], ['peq' => array_fill(0, 7, $peak), 'comp' => ['ratio' => 15]]]];
    }

    public function testFreeBandsSkipActivePassAndAllpassBands(): void
    {
        self::assertSame([0, 2, 3], array_keys(AutoEq::free(self::state(), 8, 4)));
        self::assertSame([0, 1, 2, 3], array_keys(AutoEq::free(self::state(), 9, 4)));
        self::assertSame(3, AutoEq::fitBands(self::state(), [8, 9], 4));
        self::assertSame(3, \count(AutoEq::restoreFrames(self::state(), [8], 4)));
    }

    public function testWarningsNameTheKeptBand(): void
    {
        self::assertSame([], AutoEq::warnings(self::state(), [8]));
        self::assertSame(['Band 2 of Out1 holds a high pass and stays as it is.'], AutoEq::warnings(self::state(), [8], 4));
    }

    public function testNoFreeBandRefuses(): void
    {
        $state = self::state();
        $state['outputs'][0]['peq'][0] = ['type' => 3, 'bypass' => false] + $state['outputs'][0]['peq'][0];

        $this->expectExceptionMessage('none is free');
        AutoEq::fitBands($state, [8], 2);
    }
}
