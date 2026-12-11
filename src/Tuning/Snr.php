<?php

namespace App\Tuning;

use App\Measurement\Spectrum;
use App\Measurement\Transfer;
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
    /** Below this many dB in its best octave, no shot rises above the room: mic muted, wrong input or speakers off. */
    public const DEAD_DB = 3.0;
    /** Index of every octave centre in Labels::TONE_FREQUENCIES, 125 Hz to 16 kHz. */
    private const CENTRES = [8, 11, 14, 17, 20, 23, 26, 29];
    private const SEGMENT = 8192;

    /**
     * Octave levels in dBFS of the lead of a recording, null when the lead is too short for one segment.
     *
     * The shots start in the recording at $lead + $lag (the start offset of aplay and arecord), so a negative lag
     * of the first shot ends the window earlier, which keeps the first shot out of the noise.
     *
     * @param list<float> $recording the mic channel from sample 0
     * @param int         $lag       whole-sample lag of the first shot, see Transfer::$lag
     *
     * @return list<array{hz: float, db: float}>|null
     */
    public static function noise(array $recording, int $lead = LaptopRig::LEAD, int $lag = 0): ?array
    {
        $from = (int) (0.05 * Scale::SAMPLE_RATE);
        $to = min(\count($recording), $lead + min(0, $lag) - (int) (0.1 * Scale::SAMPLE_RATE));
        if ($to - $from < self::SEGMENT) {
            return null;
        }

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
     * The SNR of the best octave per shot index: below WARN_DB the shot is doubtful, below DEAD_DB nothing rises
     * above the room. Empty for a take without a noise reading.
     *
     * @param list<list<array{hz: float, db: float}>> $snr per shot, see TakeSet::$snr
     *
     * @return array<int, float>
     */
    public static function best(array $snr): array
    {
        return array_map(static fn (array $octaves): float => max(array_column($octaves, 'db')), array_filter($snr, static fn (array $octaves): bool => [] !== $octaves));
    }

    /**
     * True when the take has a noise reading and no shot rises DEAD_DB above it in any octave.
     *
     * @param list<list<array{hz: float, db: float}>> $snr per shot, see TakeSet::$snr
     */
    public static function dead(array $snr): bool
    {
        $best = self::best($snr);

        return [] !== $best && max($best) < self::DEAD_DB;
    }

    /**
     * One warning per shot whose best octave stays below WARN_DB.
     *
     * @param list<Shot>                              $shots
     * @param list<list<array{hz: float, db: float}>> $snr   per shot, see TakeSet::$snr
     *
     * @return list<string>
     */
    public static function warnings(array $shots, array $snr): array
    {
        $warnings = [];
        foreach (self::best($snr) as $k => $db) {
            if ($db < self::WARN_DB) {
                $warnings[] = \sprintf('Shot %s: low SNR, best octave %+.1f dB (below %.0f). Raise --level or check the mic and its mute.', $shots[$k]->label, $db, self::WARN_DB);
            }
        }

        return $warnings;
    }

    /**
     * Signal minus noise per octave.
     *
     * @param list<array{hz: float, db: float}> $signal octave levels of one shot, see octaves()
     * @param list<array{hz: float, db: float}> $noise
     *
     * @return list<array{hz: float, db: float}>
     */
    public static function subtract(array $signal, array $noise): array
    {
        return array_map(
            static fn (array $s, array $n): array => ['hz' => $s['hz'], 'db' => round($s['db'] - $n['db'], 2)],
            $signal,
            $noise,
        );
    }

    /**
     * The centre frequency of every shot that plays one output alone, null for shots of several outputs, whose
     * curves are no way of a crossing.
     *
     * @return array<int, float|null>
     */
    public static function centres(TakeSet $set): array
    {
        return array_map(
            static fn (Shot $shot, Transfer $t): ?float => 1 === \count($shot->outputs) ? Check::centre($t) : null,
            $set->shots,
            $set->transfers,
        );
    }

    /**
     * The crossings of shots next to each other in centre frequency: the octave where the lower shot's SNR curve
     * falls below the higher one's, and the lowest SNR of both shots in the two octaves around it.
     *
     * @param array<int, list<array{hz: float, db: float}>> $snr     per shot index, shots without a reading left out
     * @param array<int, float|null>                        $centres per shot index, see centres()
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
