<?php

namespace App\Tests\Measurement;

use App\Filter\Chain;
use App\Measurement\Excitation;
use App\Measurement\Fft;
use App\Measurement\SoftwareOutputs;
use App\Model\Device;
use App\Protocol\Scale;
use PHPUnit\Framework\TestCase;

final class SoftwareOutputsTest extends TestCase
{
    private const SIZE = 8192;

    /**
     * Out1 of the demo with every filter off, at 0 dB.
     *
     * @return array<string, mixed>
     */
    private static function plain(): array
    {
        $output = Device::parse((string) file_get_contents(__DIR__.'/../../resources/demo_config.bin'))->toArray()['outputs'][0];
        $output = ['gain' => 280, 'mute' => false, 'phase' => false, 'delay' => 0, 'eq_bypass' => false, 'route' => max(1, $output['route'])] + $output;
        $output['hpf']['slope'] = 0;
        $output['lpf']['slope'] = 0;
        foreach (array_keys($output['peq']) as $b) {
            $output['peq'][$b]['bypass'] = true;
        }

        return $output;
    }

    public function testAPeakRendersTheChainsResponse(): void
    {
        $output = self::plain();
        $output['peq'][0] = ['type' => 0, 'freq' => 170, 'q' => 10, 'gain' => 60, 'bypass' => false];
        $period = Excitation::pinkPeriod(1, -20.0, self::SIZE);
        $fft = new Fft(self::SIZE);
        [$xr, $xi] = $fft->transform($period);
        [$yr, $yi] = $fft->transform(SoftwareOutputs::render($period, $output));
        $chain = Chain::output($output);
        foreach ([100, 500, 1000, 2000, 8000] as $hz) {
            $k = (int) round($hz * self::SIZE / 48000);
            $ratio = 10 * log10(($yr[$k] ** 2 + $yi[$k] ** 2) / ($xr[$k] ** 2 + $xi[$k] ** 2));
            self::assertEqualsWithDelta($chain->db($k * 48000 / self::SIZE), $ratio, 0.01, $hz.' Hz');
        }
        self::assertLessThan(-5.5, $chain->db(1000.1));
    }

    public function testMuteDelayAndPolarity(): void
    {
        $period = Excitation::pinkPeriod(1, -20.0, self::SIZE);
        $output = self::plain();
        self::assertSame(array_fill(0, self::SIZE, 0.0), SoftwareOutputs::render($period, ['mute' => true] + $output));
        self::assertSame(array_fill(0, self::SIZE, 0.0), SoftwareOutputs::render($period, ['gain' => Scale::GAIN_MUTED] + $output));
        self::assertSame(array_fill(0, self::SIZE, 0.0), SoftwareOutputs::render($period, ['route' => 0] + $output));

        $delayed = SoftwareOutputs::render($period, ['delay' => 12] + $output);
        $inverted = SoftwareOutputs::render($period, ['phase' => true] + $output);
        foreach ([0, 5, 100, 8000] as $n) {
            self::assertEqualsWithDelta($period[($n - 12 + self::SIZE) % self::SIZE], $delayed[$n], 1e-9);
            self::assertEqualsWithDelta(-$period[$n], $inverted[$n], 1e-9);
        }
    }

    public function testWarnsAboutACompressor(): void
    {
        self::assertSame([], SoftwareOutputs::warnings(8, ['comp' => ['ratio' => 0]]));
        self::assertStringContainsString('Out1', SoftwareOutputs::warnings(8, ['comp' => ['ratio' => 3]])[0]);
    }
}
