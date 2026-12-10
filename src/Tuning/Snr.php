<?php

namespace App\Tuning;

use App\Measurement\Spectrum;
use App\Protocol\Scale;

/**
 * Signal-to-noise ratio per octave of a take: the background noise comes from the silent lead before its first
 * shot (LaptopRig::LEAD), so it holds the conditions of the same take at no extra cost.
 *
 * Levels are the third-octave powers of Spectrum::bands(), summed per octave from 125 Hz to 16 kHz. The lead
 * window skips its first 50 ms and ends 100 ms before the first shot plays.
 */
final class Snr
{
    /** Below this many dB around a crossing, check flags the shots "noisy". */
    public const WARN_DB = 10.0;
    /** Index of every octave centre in Labels::TONE_FREQUENCIES, 125 Hz to 16 kHz. */
    private const CENTRES = [8, 11, 14, 17, 20, 23, 26, 29];
    private const SEGMENT = 8192;

    /**
     * Octave levels in dBFS of the lead of a recording.
     *
     * @param list<float> $recording the mic channel from sample 0
     *
     * @return list<array{hz: float, db: float}>
     */
    public static function noise(array $recording, int $lead = LaptopRig::LEAD): array
    {
        $from = (int) (0.05 * Scale::SAMPLE_RATE);
        $to = $lead - (int) (0.1 * Scale::SAMPLE_RATE);

        return self::octaves(\array_slice($recording, $from, $to - $from));
    }

    /**
     * Octave levels in dBFS, from 125 Hz to 16 kHz.
     *
     * @param list<float> $samples at least 8192
     *
     * @return list<array{hz: float, db: float}>
     */
    public static function octaves(array $samples): array
    {
        $thirds = (new Spectrum(self::SEGMENT))->bands($samples, Scale::SAMPLE_RATE);
        $octaves = [];
        foreach (self::CENTRES as $i) {
            $power = 0.0;
            foreach ([$i - 1, $i, $i + 1] as $j) {
                $power += 10 ** ($thirds[$j]['db'] / 10);
            }
            $octaves[] = ['hz' => round($thirds[$i]['hz'], 1), 'db' => round(10 * log10($power), 2)];
        }

        return $octaves;
    }

    /**
     * Signal minus noise per octave.
     *
     * @param list<array{hz: float, db: float}> $noise
     * @param list<float>                       $measured the analysed samples of one shot
     *
     * @return list<array{hz: float, db: float}>
     */
    public static function ratio(array $noise, array $measured): array
    {
        return array_map(
            static fn (array $s, array $n): array => ['hz' => $s['hz'], 'db' => round($s['db'] - $n['db'], 2)],
            self::octaves($measured),
            $noise,
        );
    }

    /**
     * The crossings of shots next to each other in centre frequency: the octave where the lower shot's SNR curve
     * falls below the higher one's, and the lowest SNR of both shots in the two octaves around it.
     *
     * @param array<int, list<array{hz: float, db: float}>> $snr     per shot index, shots without a reading left out
     * @param array<int, float|null>                        $centres per shot index, see Check::centre()
     *
     * @return list<array{low: int, high: int, hz: float, db: float}>
     */
    public static function crossings(array $snr, array $centres): array
    {
        $order = array_keys(array_filter($centres, static fn (?float $c, int $k): bool => null !== $c && isset($snr[$k]), \ARRAY_FILTER_USE_BOTH));
        usort($order, static fn (int $a, int $b): int => $centres[$a] <=> $centres[$b]);
        $crossings = [];
        for ($i = 0; $i + 1 < \count($order); ++$i) {
            [$low, $high] = [$snr[$order[$i]], $snr[$order[$i + 1]]];
            for ($o = 0; $o + 1 < \count($low); ++$o) {
                $d0 = $low[$o]['db'] - $high[$o]['db'];
                $d1 = $low[$o + 1]['db'] - $high[$o + 1]['db'];
                if ($d0 >= 0 && $d1 < 0) {
                    $crossings[] = [
                        'low' => $order[$i],
                        'high' => $order[$i + 1],
                        'hz' => $low[$o]['hz'] * 2 ** ($d0 / ($d0 - $d1)),
                        'db' => min($low[$o]['db'], $low[$o + 1]['db'], $high[$o]['db'], $high[$o + 1]['db']),
                    ];
                    break;
                }
            }
        }

        return $crossings;
    }
}
