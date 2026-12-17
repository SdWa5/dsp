<?php

namespace App\Tests\AutoEq;

use App\AutoEq\AutoEq;
use App\AutoEq\Session;
use App\Measurement\Response;
use App\Protocol\Scale;
use App\Tests\Support\Signals;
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
        self::assertSame(3, \count(AutoEq::free(self::state(), 8, 4)));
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

    public function testMicChannelsParses(): void
    {
        self::assertSame([5, 6], AutoEq::micChannels('5,6'));
        self::assertSame([2], AutoEq::micChannels(' 2 '));
        self::assertSame([5, 6], AutoEq::micChannels([5, 6]));
        self::assertSame([3], AutoEq::micChannels(3));
        foreach (['0', '5,5', '', 'a', '33', [], 1.5] as $invalid) {
            try {
                AutoEq::micChannels($invalid);
                self::fail(\sprintf('Accepted %s.', var_export($invalid, true)));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('distinct inputs from 1 to 32', $e->getMessage());
            }
        }
    }

    public function testSpectrumAveragesTwoMicChannels(): void
    {
        $noise = array_map(static fn (float $v): float => 0.25 * $v, Signals::pinkNoise(2 * Scale::SAMPLE_RATE));
        $louder = array_map(static fn (float $v): float => 2 * $v, $noise);
        $wav = tempnam(sys_get_temp_dir(), 'sdwa5-dsp-two-mics-');
        file_put_contents($wav, Signals::wav([$noise, $louder], 24));
        try {
            $one = AutoEq::spectrum($wav, [1]);
            $two = AutoEq::spectrum($wav, [1, 2]);
        } finally {
            unlink($wav);
        }
        $differences = [];
        foreach ($one->freqs as $i => $hz) {
            if ($hz >= 200 && $hz <= 10000) {
                $differences[] = $two->db[$i] - $one->db[$i];
            }
        }
        // power average of 1 and 4 against 1
        self::assertEqualsWithDelta(10 * log10(5 / 2), array_sum($differences) / \count($differences), 0.1);
    }

    public function testSpectrumTakesEachMicsCalibrationOffBeforeTheAverage(): void
    {
        $noise = array_map(static fn (float $v): float => 0.25 * $v, Signals::pinkNoise(2 * Scale::SAMPLE_RATE));
        $louder = array_map(static fn (float $v): float => 2 * $v, $noise);
        $wav = tempnam(sys_get_temp_dir(), 'sdwa5-dsp-two-mics-');
        file_put_contents($wav, Signals::wav([$noise, $louder], 24));
        try {
            $one = AutoEq::spectrum($wav, [1]);
            $both = AutoEq::spectrum($wav, [1, 2], [2 => new Response([20.0, 20000.0], [20 * log10(2), 20 * log10(2)])]);
        } finally {
            unlink($wav);
        }
        foreach ($one->freqs as $i => $hz) {
            if ($hz >= 200 && $hz <= 10000) {
                self::assertEqualsWithDelta($one->db[$i], $both->db[$i], 0.01, \sprintf('at %.0f Hz', $hz));
            }
        }
    }

    public function testSessionReadsTheSingleMicChannelOfOlderFiles(): void
    {
        self::assertSame([3], Session::fromArray(['id' => 'x', 'outputs' => [8], 'mic_channel' => 3])->micChannels);
        self::assertSame([5, 6], Session::fromArray(['id' => 'x', 'outputs' => [8], 'mic_channels' => [5, 6]])->micChannels);
    }
}
