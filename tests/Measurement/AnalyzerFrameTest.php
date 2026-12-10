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

    public function testTheDelayFinderAndPolarityAndTheCompensatedPhase(): void
    {
        $noise = self::noise(16384);
        $lag = 37;
        $mic = array_map(static fn (float $v): float => -0.5 * $v, [...array_fill(0, $lag, 0.0), ...\array_slice($noise, 0, -$lag)]);

        $frame = AnalyzerFrame::compute($mic, $noise, 16384);
        self::assertSame($lag, $frame['delay']);
        self::assertSame(-1, $frame['polarity']);

        $compensated = AnalyzerFrame::compute($mic, $noise, 16384, delay: $lag);
        $band = self::band($compensated['freqs'], 1000.0);
        self::assertNotNull($compensated['re']);
        self::assertNotNull($compensated['im']);
        self::assertNotNull($compensated['ref']);
        [$re, $im, $ref, $micPower] = [$compensated['re'][$band], $compensated['im'][$band], $compensated['ref'][$band], $compensated['mic'][$band]];
        // H = -0.5: gain -6 dB, phase 180°, coherence close to 1
        self::assertEqualsWithDelta(-6.02, 10 * log10(($re * $re + $im * $im) / ($ref * $ref)), 0.3);
        self::assertEqualsWithDelta(180.0, abs(rad2deg(atan2($im, $re))), 5.0);
        self::assertGreaterThan(0.95, ($re * $re + $im * $im) / ($ref * $micPower));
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
