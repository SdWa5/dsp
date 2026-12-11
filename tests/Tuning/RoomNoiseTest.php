<?php

namespace App\Tests\Tuning;

use App\Tuning\RoomNoise;
use PHPUnit\Framework\TestCase;

/**
 * The floor is the lead noise of a quiet Bose × headset take at A2 (tests/fixtures/low-snr/good.json).
 */
final class RoomNoiseTest extends TestCase
{
    public function testExcessIsTheWorstOctaveInTheBand(): void
    {
        $floor = self::floor();
        self::assertSame(['db' => 0.0, 'hz' => 251.2], RoomNoise::excess($floor, $floor));
        $louder = self::shift($floor, [1000 => 8.0, 126 => 20.0, 7943 => 20.0]);
        self::assertSame(['db' => 8.0, 'hz' => 1000.0], RoomNoise::excess($louder, $floor));
        self::assertNull(RoomNoise::excess($floor, []));
    }

    public function testFloorKeepsTheMinimumPerOctave(): void
    {
        $floor = self::floor();
        self::assertSame($floor, RoomNoise::floor(null, $floor));
        $lower = RoomNoise::floor($floor, self::shift($floor, [1000 => -3.0, 2000 => 5.0]));
        self::assertSame(-74.9, $lower[3]['db']);
        self::assertSame(-70.69, $lower[4]['db']);
    }

    public function testOneLoudBlockCountsButTheFirstIsSkipped(): void
    {
        $quiet = self::sine(0.0001, 5);
        $levels = RoomNoise::octaves($quiet);
        self::assertNotNull($levels);
        $burst = $quiet;
        array_splice($burst, 3 * RoomNoise::BLOCK, RoomNoise::BLOCK, self::sine(0.1, 1));
        $excess = RoomNoise::excess(RoomNoise::octaves($burst) ?? [], $levels);
        self::assertNotNull($excess);
        self::assertSame(1000.0, $excess['hz']);
        self::assertGreaterThan(50.0, $excess['db']);

        $click = $quiet;
        array_splice($click, 0, RoomNoise::BLOCK, self::sine(0.1, 1));
        self::assertSame($levels, RoomNoise::octaves($click));
        self::assertNull(RoomNoise::octaves(self::sine(0.1, 1)));
    }

    /**
     * @return list<array{hz: float, db: float}>
     */
    private static function floor(): array
    {
        $take = json_decode((string) file_get_contents(__DIR__.'/../fixtures/low-snr/good.json'), true);

        return array_values(array_map(static fn (array $o): array => ['hz' => (float) $o['hz'], 'db' => (float) $o['db']], $take['noise']));
    }

    /**
     * @param list<array{hz: float, db: float}> $octaves
     * @param array<int, float>                 $db      added per rounded octave centre
     *
     * @return list<array{hz: float, db: float}>
     */
    private static function shift(array $octaves, array $db): array
    {
        return array_map(static fn (array $o): array => ['hz' => $o['hz'], 'db' => round($o['db'] + ($db[(int) round($o['hz'])] ?? $db[(int) round($o['hz'], -1)] ?? 0.0), 2)], $octaves);
    }

    /**
     * @return list<float> a 1 kHz sine over whole blocks
     */
    private static function sine(float $amplitude, int $blocks): array
    {
        $samples = [];
        for ($i = 0; $i < $blocks * RoomNoise::BLOCK; ++$i) {
            $samples[] = $amplitude * sin(2 * M_PI * 1000 * $i / 48000);
        }

        return $samples;
    }
}
