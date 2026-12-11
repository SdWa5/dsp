<?php

namespace App\Tests\Measurement;

use App\Measurement\Decay;
use PHPUnit\Framework\TestCase;

final class DecayTest extends TestCase
{
    /**
     * Exponentially decaying noise with the given RT60 over a floor of 1e-4.
     *
     * @return list<float>
     */
    private static function room(float $rt60, int $count): array
    {
        mt_srand(3);
        $samples = [];
        for ($n = 0; $n < $count; ++$n) {
            $envelope = 10 ** (-3 * $n / 48000 / $rt60);
            $samples[] = ($envelope + 1e-4) * (mt_rand() / mt_getrandmax() * 2 - 1);
        }

        return $samples;
    }

    public function testMeasuresTheDecayIntoTheFloor(): void
    {
        // 80 dB of range at 60 dB per 0.5 s reaches the floor plus 3 dB after ca. 0.7 s
        $seconds = Decay::seconds(self::room(0.5, 65536));
        self::assertNotNull($seconds);
        self::assertEqualsWithDelta(0.7, $seconds, 0.08);
    }

    public function testALongDecayReachesTheWindow(): void
    {
        $seconds = Decay::seconds(self::room(1.5, 65536));
        self::assertNotNull($seconds);
        self::assertGreaterThanOrEqual(Decay::FRACTION * 65536 / 48000, $seconds);
    }

    public function testNoiseAloneShowsNoDecay(): void
    {
        self::assertNull(Decay::seconds(array_map(static fn (int $n): float => 1e-4 * sin($n * 0.7), range(0, 47999))));
        self::assertNull(Decay::seconds([0.1, 0.2]));
    }
}
