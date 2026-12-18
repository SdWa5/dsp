<?php

namespace App\Tests\Dcx;

use App\Dcx\DcxException;
use App\Dcx\DcxState;
use App\Dcx\Frame;
use App\Dcx\Tables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DcxStateTest extends TestCase
{
    public function testTablesCoverEveryParameterOfTheSources(): void
    {
        // DuinoDCX Ultradrive.h lines 124-126: 15 setup entries in use, 4 inputs × 62, 6 outputs × 74
        self::assertCount(15 + 4 * 62 + 6 * 74, Tables::LOCATIONS);
        self::assertCount(15 + 4 * 62 + 6 * 74, DcxState::addresses());
    }

    /**
     * Every location holds its largest raw value and reads it back, and no other value changes.
     */
    public function testEveryLocationRoundTrips(): void
    {
        $blank = DcxState::blank();
        foreach (DcxState::addresses() as [$channel, $param]) {
            [, , , $msbByte, , , $highByte] = Tables::LOCATIONS[$channel.':'.$param];
            $max = $highByte >= 0 ? 300 : ($msbByte >= 0 ? 255 : 127);
            $state = $blank->with($channel, $param, $max);

            self::assertSame($max, $state->raw($channel, $param), DcxState::path($channel, $param));
            self::assertSame([[$channel, $param, $max]], $blank->diff($state), DcxState::path($channel, $param));
        }
    }

    public function testDumpBytesStaySevenBit(): void
    {
        $state = FieldState::state()->with(5, 75, 2000)->with(10, 5, 4000);

        foreach ([0, 1] as $part) {
            $data = substr($state->part($part), 1, -1);
            self::assertSame(0, preg_match('/[\x80-\xFF]/', $data), "part $part");
        }
    }

    public function testRefusesABrokenPart(): void
    {
        $this->expectException(DcxException::class);

        new DcxState(substr(DcxState::blank()->part(0), 0, -2).Frame::END, DcxState::blank()->part(1));
    }

    public function testRefusesARawValueTheLocationCannotHold(): void
    {
        $this->expectException(\OutOfRangeException::class);

        // OUT1 mute has neither carrier bit nor high byte
        DcxState::blank()->with(5, 3, 128);
    }

    public function testFieldStateReadsAsTheFieldSessionDescribes(): void
    {
        $state = FieldState::state()->toArray();

        self::assertSame('but24', $state['outputs'][1]['highpass_filter']);
        self::assertSame(100.0, $state['outputs'][1]['highpass_frequency']);
        self::assertSame(2510.0, $state['outputs'][3]['lowpass_frequency']);
        self::assertSame(2510.0, $state['outputs'][4]['highpass_frequency']);
        self::assertSame('off', $state['outputs'][2]['lowpass_filter']);
        self::assertSame(['frequency' => 12000.0, 'q' => 1.0, 'gain' => -2.0, 'type' => 'Bandpass', 'shelving' => '6dB'], $state['outputs'][2]['eqs'][2]);
        self::assertSame(-3.0, $state['outputs'][4]['eqs'][1]['gain']);
        self::assertSame(['A', 'A', 'B', 'B', 'A', 'A'], array_column($state['outputs'], 'source'));
        self::assertSame([true, true, true, true, true, true], array_column($state['outputs'], 'mute'));
        self::assertEqualsWithDelta(6.5, $state['outputs'][2]['delay_ms'], 0.002);
        self::assertSame(0.0, $state['outputs'][5]['delay_ms']);
        self::assertSame(0.0, $state['inputs']['A']['gain']);
    }

    /**
     * dcx-ui Delay.js: long delay in cm plus short delay in mm, the speed of sound by the air temperature only with
     * delay correction on.
     */
    public function testDelayFollowsAirTemperatureOnlyWithCorrection(): void
    {
        $state = FieldState::build(['out1.delay_on' => true, 'out1.long_delay' => 100, 'out1.short_delay' => 10, 'setup.air_temperature' => 0]);

        self::assertEqualsWithDelta(1010 / 343.42, $state->delayMs(5), 1e-9);
        self::assertEqualsWithDelta(1010 / 331.3, FieldState::build(['setup.delay_correction_on' => true], $state)->delayMs(5), 1e-9);
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function paths(): iterable
    {
        yield 'output gain' => ['out2.gain', 6, 2];
        yield 'input mute' => ['inB.mute', 2, 3];
        yield 'sum input' => ['inSum.long_delay', 4, 5];
        yield 'eq' => ['out1.eq2.frequency', 5, 24];
        yield 'last eq' => ['out6.eq9.shelving', 10, 63];
        yield 'output only' => ['out6.short_delay', 10, 75];
        yield 'setup' => ['setup.air_temperature', 0, 11];
        yield 'setup after the gap' => ['setup.input_c_sum_gain', 0, 24];
    }

    #[DataProvider('paths')]
    public function testPathsAndAddresses(string $path, int $channel, int $param): void
    {
        self::assertSame([$channel, $param], DcxState::address($path));
        self::assertSame($path, DcxState::path($channel, $param));
    }

    public function testEveryAddressHasAPathThatLeadsBack(): void
    {
        foreach (DcxState::addresses() as [$channel, $param]) {
            self::assertSame([$channel, $param], DcxState::address(DcxState::path($channel, $param)));
        }
    }

    public function testUnknownPathsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DcxState::address('inA.short_delay');
    }

    public function testValuesConvertBothWays(): void
    {
        self::assertSame(120, DcxState::toRaw(6, 2, -3));
        self::assertSame(-3.0, DcxState::fromRaw(6, 2, 120));
        self::assertSame(1, DcxState::toRaw(5, 3, 'on'));
        self::assertSame(1, DcxState::toRaw(5, 73, 'inverted'));
        self::assertSame('Inverted', DcxState::fromRaw(5, 73, 1));
        self::assertSame(DcxState::toRaw(5, 67, 2510), DcxState::toRaw(5, 67, 2500), 'the nearest frequency');
        self::assertSame(2510.0, DcxState::fromRaw(5, 67, DcxState::toRaw(5, 67, 2500)));
        self::assertSame('#99', DcxState::fromRaw(5, 73, 99), 'an unknown enum value still reads');
    }

    public function testNumbersOutsideTheirRangeAreRefused(): void
    {
        $this->expectException(\OutOfRangeException::class);

        DcxState::toRaw(5, 2, 15.1);
    }

    public function testDiffTurnsOneStateIntoAnother(): void
    {
        $from = FieldState::neutral();
        $to = FieldState::state();

        $patched = $from;
        foreach ($from->diff($to) as [$channel, $param, $raw]) {
            $patched = $patched->with($channel, $param, $raw);
        }

        self::assertSame($to->hash(), $patched->hash());
        self::assertSame([], $to->diff($patched));
    }

    /**
     * Final Tecnare readback, 2026-11-28 at 04:36:58. The REW ZIP contains the acoustic measurements only.
     * See docs/measurements.md for the two frames' combined hash and the comparison with the nominal 6.5 ms.
     */
    public function testFieldSessionDumpFiles(): void
    {
        $part0 = FieldState::SYX_DIRECTORY.'/part0.syx';
        $part1 = FieldState::SYX_DIRECTORY.'/part1.syx';
        if (!is_file($part0) && !is_file($part1)) {
            self::markTestSkipped('Place the final Tecnare readback in files/dcx2496/ to check the field data.');
        }
        self::assertFileExists($part0);
        self::assertFileExists($part1);
        $dump = new DcxState((string) file_get_contents($part0), (string) file_get_contents($part1));
        self::assertSame('c13d29a2f462477dc73be5d69a35fee6c2d97d2c103a746d12cbbfa6b728291c', $dump->hash(), 'Expected the final pair of frames from 04:36:58.');
        $state = $dump->toArray();

        self::assertSame(100.0, $state['outputs'][1]['highpass_frequency']);
        self::assertSame(2510.0, $state['outputs'][1]['lowpass_frequency']);
        self::assertSame(2510.0, $state['outputs'][2]['highpass_frequency']);
        self::assertSame('but24', $state['outputs'][2]['highpass_filter']);
        $tops = \array_slice($state['outputs'], 0, 4);
        self::assertSame(['A', 'A', 'B', 'B'], array_column($tops, 'source'));
        self::assertSame(['Inverted', 'Inverted', 'Inverted', 'Normal'], array_column($tops, 'polarity'));
        self::assertSame([false, true, false, true], array_column($tops, 'eq_on'));
        self::assertSame([true, true, true, true, true, true], array_column($state['outputs'], 'mute'));
        foreach ($tops as $output) {
            self::assertTrue($output['delay_on']);
            self::assertSame(2230.0, $output['short_delay']);
            self::assertSame(0.0, $output['long_delay']);
            self::assertSame(6.494, $output['delay_ms']);
        }
    }

    /**
     * A unit slip, 2.5 meant as kHz, must not send bass to a horn driver.
     */
    #[TestWith([2.5])]
    #[TestWith([0])]
    #[TestWith([-100])]
    #[TestWith([25000])]
    public function testAFrequencyFarFromEveryEntryIsRefused(float $hz): void
    {
        $this->expectException(\OutOfRangeException::class);

        DcxState::toRaw(7, 67, $hz);
    }

    public function testAFrequencyTakesTheNearestEntry(): void
    {
        self::assertSame(2510.0, DcxState::fromRaw(7, 67, DcxState::toRaw(7, 67, '2500')));
        self::assertSame(20.0, DcxState::fromRaw(7, 67, DcxState::toRaw(7, 67, 19.7)));
    }
}
