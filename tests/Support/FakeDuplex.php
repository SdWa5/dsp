<?php

namespace App\Tests\Support;

use App\Measurement\Duplex;
use App\Measurement\WavReader;

/**
 * Replaces aplay and arecord in the test environment. The recording is the sum of the playback channels, each
 * with its gain, sign and delay in samples (a room with one mic), started OFFSET samples before the playback,
 * plus seeded noise. Every recorded channel holds the same signal.
 */
class FakeDuplex extends Duplex
{
    public const OFFSET = 4800;

    /** @var array<int, float> playback channel => gain */
    public static array $gains = [];
    /** @var array<int, int> playback channel => 1 or -1 */
    public static array $signs = [];
    /** @var array<int, float> playback channel => delay in samples */
    public static array $delays = [];
    public static int $offset = self::OFFSET;
    public static float $noise = 1e-4;

    public static function reset(): void
    {
        self::$gains = [1 => 1.0, 2 => 1.0];
        self::$signs = [1 => 1, 2 => 1];
        self::$delays = [1 => 140.0, 2 => 152.5];
        self::$offset = self::OFFSET;
        self::$noise = 1e-4;
    }

    public function run(string $playPath, float $playSeconds, string $playbackDevice, string $captureDevice, int $channels, string $recordPath, ?\Closure $tick = null): string
    {
        if ([] === self::$delays) {
            self::reset();
        }
        $channelCount = WavReader::read($playPath)['channels'];
        $mix = null;
        for ($c = 1; $c <= $channelCount; ++$c) {
            $samples = WavReader::read($playPath, $c)['samples'];
            $factor = (self::$gains[$c] ?? 1.0) * (self::$signs[$c] ?? 1);
            $samples = Signals::delay($samples, self::$offset + (self::$delays[$c] ?? 0.0));
            $mix = null === $mix
                ? array_map(static fn (float $x): float => $x * $factor, $samples)
                : array_map(static fn (float $m, float $x): float => $m + $x * $factor, $mix, $samples);
        }
        \assert(null !== $mix);
        mt_srand(7);
        $mix = array_map(static fn (float $x): float => $x + self::$noise * (mt_rand() / mt_getrandmax() * 2 - 1), [...$mix, ...array_fill(0, 48000, 0.0)]);
        file_put_contents($recordPath, Signals::wav(array_fill(0, max(2, $channels), $mix), 24));
        if (null !== $tick) {
            $tick($playSeconds);
        }

        return $recordPath;
    }
}
