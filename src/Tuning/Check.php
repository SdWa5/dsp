<?php

namespace App\Tuning;

use App\Measurement\Polarity;
use App\Measurement\Transfer;

/**
 * Tuning step 1: is every way alive, the right way round, in time and on the right output?
 *
 * Flags per shot: "dead" without a coherent octave or 20 dB below the loudest shot ("low SNR" instead when its best
 * octave is below Snr::WARN_DB, where a live output looks the same), "inverted", "polarity
 * unclear" without a clear peak phase or when coherent over less than 3 octaves, "late" when the first arrival
 * (onset, else the strongest) is 2 ms or more after the median, so a box whose strongest arrival is a
 * reflection is not flagged, and "swapped?" when an output expected low plays above one expected high. A filtered way, a
 * high pass above all, often has no clear impulse polarity, which step 5 settles in the crossover region.
 * A take with a noise reading (Snr) gives each shot the lowest SNR at its crossings with the shots next to it in
 * centre frequency, flagged "noisy" below Snr::WARN_DB.
 */
final class Check
{
    private const DEAD_DB = 20.0;
    private const BROADBAND_OCTAVES = 3.0;
    private const LATE_MS = 2.0;

    /**
     * @param array<string, 'low'|'high'> $expect shot label => the band its output should play
     *
     * @return list<array{output: string, rms: float, coherent: string, polarity: string, delayMs: float|null, centre: float|null, snr: float|null, flags: list<string>}>
     */
    public static function report(TakeSet $set, array $expect = []): array
    {
        $loudest = max(array_map(static fn ($levels): float => $levels->rms, $set->levels));
        $arrivals = array_values(array_filter(array_map(self::arrivalMs(...), $set->transfers), 'is_float'));
        sort($arrivals);
        $median = [] === $arrivals ? null : $arrivals[intdiv(\count($arrivals), 2)];
        $snr = [];
        foreach ([] === $set->snr ? [] : Snr::crossings($set->snr, Snr::centres($set)) as $crossing) {
            foreach ([$crossing['low'], $crossing['high']] as $k) {
                $snr[$k] = min($snr[$k] ?? \INF, $crossing['db']);
            }
        }
        $best = Snr::best($set->snr);
        $rows = [];
        foreach ($set->shots as $k => $shot) {
            $t = $set->transfers[$k];
            $range = $t->coherentRange();
            $flags = [];
            if (null === $range || $range['octaves'] < 1.0 || $set->levels[$k]->rms < $loudest - self::DEAD_DB) {
                // At low SNR a live output looks the same as a dead one
                $flags[] = isset($best[$k]) && $best[$k] < Snr::WARN_DB ? 'low SNR' : 'dead';
            }
            if (Polarity::Inverted === $t->polarity) {
                $flags[] = 'inverted';
            }
            if (Polarity::Unclear === $t->polarity || (null !== $range && $range['octaves'] < self::BROADBAND_OCTAVES)) {
                $flags[] = 'polarity unclear';
            }
            if (null !== $median && null !== ($ms = self::arrivalMs($t)) && $ms - $median >= self::LATE_MS) {
                $flags[] = 'late';
            }
            if (isset($snr[$k]) && $snr[$k] < Snr::WARN_DB) {
                $flags[] = 'noisy';
            }
            if ($set->levels[$k]->clipped > 0) {
                $flags[] = 'mic clipped';
            }
            $rows[] = [
                'output' => $shot->label,
                'rms' => $set->levels[$k]->rms,
                'coherent' => null === $range ? 'nowhere' : $range['from'].' to '.$range['to'],
                'polarity' => $t->polarity->value,
                'delayMs' => $t->delayMs(),
                'centre' => self::centre($t),
                'snr' => $snr[$k] ?? null,
                'flags' => $flags,
            ];
        }

        return self::swaps($rows, $expect);
    }

    /**
     * The first arrival in ms: the onset, else the strongest peak, null without a clear arrival.
     */
    public static function arrivalMs(Transfer $t): ?float
    {
        return null === $t->onset ? $t->delayMs() : $t->onset * 1000 / $t->rate;
    }

    /**
     * The level-weighted geometric centre of the coherent third octaves in Hz.
     */
    public static function centre(Transfer $t): ?float
    {
        [$sum, $weight] = [0.0, 0.0];
        foreach ($t->bands as $band) {
            if ($band['coherence'] >= Transfer::PHASE_COHERENCE) {
                $w = 10 ** ($band['db'] / 10);
                $sum += $w * log($band['hz']);
                $weight += $w;
            }
        }

        return $weight > 0 ? exp($sum / $weight) : null;
    }

    /**
     * @param list<array{output: string, rms: float, coherent: string, polarity: string, delayMs: float|null, centre: float|null, snr: float|null, flags: list<string>}> $rows
     * @param array<string, 'low'|'high'>                                                                                                                                $expect
     *
     * @return list<array{output: string, rms: float, coherent: string, polarity: string, delayMs: float|null, centre: float|null, snr: float|null, flags: list<string>}>
     */
    private static function swaps(array $rows, array $expect): array
    {
        $centres = array_column($rows, 'centre', 'output');
        foreach ($expect as $low => $band) {
            foreach ($expect as $high => $other) {
                if ('low' !== $band || 'high' !== $other || null === ($centres[$low] ?? null) || null === ($centres[$high] ?? null)) {
                    continue;
                }
                if ($centres[$low] > $centres[$high]) {
                    foreach ($rows as $i => $row) {
                        if (\in_array($row['output'], [$low, $high], true) && !\in_array('swapped?', $row['flags'], true)) {
                            $rows[$i]['flags'][] = 'swapped?';
                        }
                    }
                }
            }
        }

        return $rows;
    }
}
