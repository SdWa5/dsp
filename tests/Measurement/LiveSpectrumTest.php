<?php

namespace App\Tests\Measurement;

use App\Measurement\LiveSpectrum;
use App\Measurement\WavTail;
use App\Tests\Support\Signals;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class LiveSpectrumTest extends TestCase
{
    /**
     * @return list<float>
     */
    private static function sine(float $hz, float $amplitude, int $count): array
    {
        return array_map(static fn (int $n): float => $amplitude * sin(2 * M_PI * $hz * $n / 48000), range(0, $count - 1));
    }

    public function testAFullScaleSineReadsZeroInItsBand(): void
    {
        $spectrum = new LiveSpectrum();
        self::assertNull($spectrum->db());
        $spectrum->update(self::sine(1000.0, 1.0, LiveSpectrum::SIZE));
        $db = $spectrum->db();
        self::assertNotNull($db);
        $distance = array_map(static fn (float $f): float => abs(log($f / 1000.0)), $spectrum->freqs);
        asort($distance);
        self::assertEqualsWithDelta(0.0, $db[(int) array_key_first($distance)], 0.5);
        self::assertLessThan(-40.0, $db[0]);
    }

    public function testTheAverageMovesByAlpha(): void
    {
        $spectrum = new LiveSpectrum(alpha: 0.5);
        $spectrum->update(self::sine(1000.0, 1.0, LiveSpectrum::SIZE));
        $loud = $spectrum->db();
        $spectrum->update(array_fill(0, LiveSpectrum::SIZE, 0.0));
        $half = $spectrum->db();
        self::assertNotNull($loud);
        self::assertNotNull($half);
        arsort($loud);
        $peak = (int) array_key_first($loud);
        self::assertEqualsWithDelta($loud[$peak] - 3.01, $half[$peak], 0.1);
    }

    public function testWavTailReadsTheNewestFramesOfAGrowingFile(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-tail-'.bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $path = $dir.'/growing.wav';
            self::assertNull(WavTail::newest($path, 10, [1]));
            $left = array_map(static fn (int $n): float => $n / 1000, range(0, 999));
            $right = array_map(static fn (float $x): float => -$x, $left);
            file_put_contents($path, Signals::wav([$left, $right], 24));

            $tail = WavTail::newest($path, 10, [1, 2]);
            self::assertNotNull($tail);
            self::assertSame(48000, $tail['rate']);
            self::assertCount(10, $tail['samples'][1]);
            self::assertEqualsWithDelta(0.999, $tail['samples'][1][9], 1e-5);
            self::assertEqualsWithDelta(-0.990, $tail['samples'][2][0], 1e-5);
            self::assertCount(1000, WavTail::newest($path, 5000, [1])['samples'][1] ?? []);
        } finally {
            (new Filesystem())->remove($dir);
        }
    }
}
