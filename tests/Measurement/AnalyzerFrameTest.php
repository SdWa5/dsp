<?php

namespace App\Tests\Measurement;

use App\Measurement\AnalyzerFrame;
use PHPUnit\Framework\TestCase;

final class AnalyzerFrameTest extends TestCase
{
    public function testAFullScaleSineReadsZeroDbInItsBandWithEveryWindow(): void
    {
        $sine = self::sine(1000.0, 8192);
        foreach (AnalyzerFrame::WINDOWS as $window) {
            $frame = AnalyzerFrame::compute($sine, null, 8192, $window);
            $band = self::band($frame['freqs'], 1000.0);
            // Bands of one twelfth octave catch most but, for the wide windows, not all of the leakage
            self::assertEqualsWithDelta(0.0, 10 * log10($frame['mic'][$band]), 'rect' === $window ? 1.5 : 0.6, $window);
            self::assertNull($frame['re']);
        }
    }

    public function testTheCrossSpectrumOfAlignedWindows(): void
    {
        $noise = self::noise(16384);
        $mic = array_map(static fn (float $v): float => -0.5 * $v, $noise);

        $frame = AnalyzerFrame::compute($mic, $noise, 16384);
        $band = self::band($frame['freqs'], 1000.0);
        self::assertNotNull($frame['re']);
        self::assertNotNull($frame['im']);
        self::assertNotNull($frame['ref']);
        [$re, $im, $ref, $micPower] = [$frame['re'][$band], $frame['im'][$band], $frame['ref'][$band], $frame['mic'][$band]];
        // H = -0.5: gain -6 dB, phase 180°, coherence close to 1
        self::assertEqualsWithDelta(-6.02, 10 * log10(($re * $re + $im * $im) / ($ref * $ref)), 0.3);
        self::assertEqualsWithDelta(180.0, abs(rad2deg(atan2($im, $re))), 5.0);
        self::assertGreaterThan(0.95, ($re * $re + $im * $im) / ($ref * $micPower));
    }

    public function testTheImpulseResponsePeaksAtTheRemainingDelay(): void
    {
        $noise = self::noise(16384 + 10);
        $reference = \array_slice($noise, 10);
        // The mic hears the reference 10 frames later at half the level
        $mic = array_map(static fn (float $v): float => 0.5 * $v, \array_slice($noise, 0, 16384));

        $frame = AnalyzerFrame::compute($mic, $reference, 16384, impulse: true);

        self::assertNotNull($frame['ir']);
        self::assertNotNull($frame['irh']);
        self::assertCount(AnalyzerFrame::IR_PRE + AnalyzerFrame::IR_POST, $frame['ir']);
        $magnitudes = array_map(abs(...), $frame['ir']);
        $peak = (int) array_search(max($magnitudes), $magnitudes, true);
        self::assertSame(AnalyzerFrame::IR_PRE + 10, $peak);
        self::assertEqualsWithDelta(0.5, $frame['ir'][$peak], 0.1);
        $envelope = array_map(static fn (float $re, float $im): float => $re * $re + $im * $im, $frame['ir'], $frame['irh']);
        self::assertSame($peak, (int) array_search(max($envelope), $envelope, true));
        self::assertNull(AnalyzerFrame::compute($mic, null, 16384, impulse: true)['ir']);
        self::assertNull(AnalyzerFrame::compute($mic, $reference, 16384)['irh']);
    }

    public function testMultiTimeWindowShortensWithFrequency(): void
    {
        self::assertSame(32768, AnalyzerFrame::mtwSize(20.0, 32768));
        self::assertSame(2048, AnalyzerFrame::mtwSize(1000.0, 32768));
        self::assertSame(1024, AnalyzerFrame::mtwSize(20000.0, 32768));
        self::assertSame(8192, AnalyzerFrame::mtwSize(20.0, 8192));
    }

    public function testMultiTimeWindowKeepsLevelsAndTransfer(): void
    {
        $sine = self::sine(1000.0, 32768);
        $frame = AnalyzerFrame::compute($sine, null, 32768, mtw: true);
        self::assertEqualsWithDelta(0.0, 10 * log10($frame['mic'][self::band($frame['freqs'], 1000.0)]), 0.5);

        $noise = self::noise(32768);
        $mic = array_map(static fn (float $v): float => -0.5 * $v, $noise);
        $frame = AnalyzerFrame::compute($mic, $noise, 32768, mtw: true);
        self::assertNotNull($frame['re']);
        self::assertNotNull($frame['im']);
        self::assertNotNull($frame['ref']);
        foreach ([100.0, 1000.0, 10000.0] as $hz) {
            $band = self::band($frame['freqs'], $hz);
            [$re, $im, $ref] = [$frame['re'][$band], $frame['im'][$band], $frame['ref'][$band]];
            self::assertEqualsWithDelta(-6.02, 10 * log10(($re * $re + $im * $im) / ($ref * $ref)), 0.3, (string) $hz);
        }
    }

    public function testBadSettingsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AnalyzerFrame::compute([0.0], null, 1000);
    }

    public function testAnUnknownWindowIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AnalyzerFrame::window('kaiser', 16);
    }

    /**
     * @return list<float>
     */
    private static function sine(float $hz, int $n): array
    {
        return array_map(static fn (int $i): float => sin(2 * M_PI * $hz * $i / 48000), range(0, $n - 1));
    }

    /**
     * @return list<float>
     */
    private static function noise(int $n): array
    {
        mt_srand(7);

        return array_map(static fn (): float => mt_rand() / mt_getrandmax() - 0.5, range(1, $n));
    }

    /**
     * @param list<float> $freqs
     */
    private static function band(array $freqs, float $hz): int
    {
        $nearest = 0;
        foreach ($freqs as $i => $f) {
            if (abs(log($f / $hz)) < abs(log($freqs[$nearest] / $hz))) {
                $nearest = $i;
            }
        }

        return $nearest;
    }
}
