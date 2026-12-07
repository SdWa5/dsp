<?php

namespace App\Measurement;

use App\Protocol\Scale;

/**
 * Writes PCM or IEEE float WAV files, the counterpart of WavReader. Samples outside -1..1 are clipped.
 */
final class WavWriter
{
    /**
     * @param list<list<float>> $channels equal length, one list per channel
     */
    public static function encode(array $channels, int $bits = 24, bool $float = false, int $rate = Scale::SAMPLE_RATE): string
    {
        $width = intdiv($bits, 8);
        $data = '';
        foreach (array_keys($channels[0]) as $i) {
            foreach ($channels as $channel) {
                $v = max(-1.0, min(1.0, $channel[$i]));
                $data .= match (true) {
                    $float => pack('g', $v),
                    16 === $bits => pack('v', (int) round($v * 32767) & 0xFFFF),
                    24 === $bits => substr(pack('V', (int) round($v * 8388607) & 0xFFFFFF), 0, 3),
                    default => pack('V', (int) round($v * 2147483647) & 0xFFFFFFFF),
                };
            }
        }
        $fmt = pack('vvVVvv', $float ? 3 : 1, \count($channels), $rate, $rate * $width * \count($channels), $width * \count($channels), $bits);

        return 'RIFF'.pack('V', 4 + 8 + \strlen($fmt) + 8 + \strlen($data)).'WAVEfmt '.pack('V', \strlen($fmt)).$fmt.'data'.pack('V', \strlen($data)).$data;
    }

    /**
     * Writes the file through a temporary file and a rename, so a reader never sees half of it.
     *
     * @param list<list<float>> $channels
     */
    public static function write(string $path, array $channels, int $bits = 24, int $rate = Scale::SAMPLE_RATE): void
    {
        $temporary = $path.'.tmp';
        if (false === @file_put_contents($temporary, self::encode($channels, $bits, false, $rate)) || !@rename($temporary, $path)) {
            @unlink($temporary);

            throw new \RuntimeException(\sprintf('Cannot write %s.', $path));
        }
    }
}
