<?php

namespace App\Measurement;

use App\Protocol\Scale;

/**
 * Periodic pink noise for measurements without a loopback reference.
 *
 * One period is synthesised in the frequency domain: magnitude 1/√f from 20 Hz to 20 kHz, OUTSIDE_DB below the
 * band edge outside it, and a seeded random phase per bin. Every bin but DC carries some energy, because the
 * transfer function divides by the reference's spectrum, which an empty bin would turn into noise over nothing.
 * Repeated periods are exactly periodic, so a linear system's response to them is its circular response, and the
 * known period serves as the reference of TransferFunction.
 */
final class Excitation
{
    public const PERIOD = 65536;
    /** Allowed period lengths: 1.37 s, 2.73 s and 5.46 s at 48 kHz */
    public const PERIODS = [65536, 131072, 262144];
    private const LOW = 20.0;
    private const HIGH = 20000.0;
    private const OUTSIDE_DB = -30.0;

    /**
     * One period scaled to $rmsDb dBFS RMS.
     *
     * @return list<float>
     */
    public static function pinkPeriod(int $seed = 1, float $rmsDb = -20.0, int $size = self::PERIOD, int $rate = Scale::SAMPLE_RATE): array
    {
        mt_srand($seed);
        $re = array_fill(0, $size, 0.0);
        $im = array_fill(0, $size, 0.0);
        $half = $size >> 1;
        for ($k = 1; $k < $half; ++$k) {
            $hz = $k * $rate / $size;
            $magnitude = match (true) {
                $hz < self::LOW => 10 ** (self::OUTSIDE_DB / 20) / sqrt(self::LOW),
                $hz > self::HIGH => 10 ** (self::OUTSIDE_DB / 20) / sqrt(self::HIGH),
                default => 1 / sqrt($hz),
            };
            $phase = 2 * M_PI * mt_rand() / mt_getrandmax();
            $re[$k] = $magnitude * cos($phase);
            $im[$k] = $magnitude * sin($phase);
            // A real signal has the conjugate spectrum at the negative frequencies
            $re[$size - $k] = $re[$k];
            $im[$size - $k] = -$im[$k];
        }
        $samples = (new Fft($size))->inverse(array_values($re), array_values($im))[0];
        $rms = sqrt(array_sum(array_map(static fn (float $x): float => $x * $x, $samples)) / $size);
        $scale = 10 ** ($rmsDb / 20) / $rms;

        return array_map(static fn (float $x): float => $x * $scale, $samples);
    }

    /**
     * $count samples of the repeated period, starting at sample $offset of it.
     *
     * @param list<float> $period
     *
     * @return list<float>
     */
    public static function tile(array $period, int $count, int $offset = 0): array
    {
        $size = \count($period);
        $samples = [];
        for ($i = 0, $j = $offset % $size; $i < $count; ++$i) {
            $samples[] = $period[$j];
            if (++$j === $size) {
                $j = 0;
            }
        }

        return $samples;
    }
}
