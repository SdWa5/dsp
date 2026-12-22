<?php

namespace App\Event;

use App\Measurement\Response;

/**
 * Third-octave band levels of a take set per mic, for venues whose reverberation spoils the coherence of the transfer
 * functions while the band levels still repeat. The same rules as tools/event/band_levels.py.
 *
 * @phpstan-type Levels array<int, array<array-key, array{hz: float, label: string, db: float, spread: float}>>
 */
final class BandLevels
{
    /** Takes store exact centres (39.8 for 40 Hz), so nominal limits get 1/12 octave of room and keep their own band */
    private const ROOM = 1.06;

    /**
     * The power mean over the takes. A calibration is subtracted only where a take had none.
     *
     * @param list<array<mixed>>   $takes        the takes of one set, as measure writes them
     * @param array<int, Response> $calibrations by input
     *
     * @return Levels by input and band, without the reference input; "spread" is the largest minus the smallest take
     */
    public static function of(array $takes, array $calibrations = []): array
    {
        $values = $labels = [];
        foreach ($takes as $take) {
            foreach (\is_array($take['channels'] ?? null) ? $take['channels'] : [] as $input => $channel) {
                if ($input === ($take['reference_input'] ?? null) || !\is_int($input) || !\is_array($channel) || !\is_array($channel['bands'] ?? null)) {
                    continue;
                }
                $calibration = null === ($channel['calibration'] ?? null) ? $calibrations[$input] ?? null : null;
                foreach ($channel['bands'] as $band) {
                    if (\is_array($band) && is_numeric($band['hz'] ?? null) && is_numeric($band['db'] ?? null)) {
                        $key = (string) (float) $band['hz'];
                        $labels[$key] = \is_string($band['label'] ?? null) ? $band['label'] : $key.'Hz';
                        $values[$input][$key][] = $band['db'] - ($calibration?->at((float) $band['hz']) ?? 0.0);
                    }
                }
            }
        }
        $levels = [];
        foreach ($values as $input => $bands) {
            ksort($bands, \SORT_NUMERIC);
            foreach ($bands as $key => $db) {
                $power = array_sum(array_map(static fn (float $level): float => 10 ** ($level / 10), $db)) / \count($db);
                $levels[$input][$key] = ['hz' => (float) $key, 'label' => $labels[$key], 'db' => 10 * log10($power), 'spread' => max($db) - min($db)];
            }
        }
        ksort($levels);

        return $levels;
    }

    /**
     * Every mic relative to its mean level over $from to $to Hz, taken from $reference when given, such as the tops for
     * a sub that has no level there.
     *
     * @param Levels      $levels
     * @param Levels|null $reference
     *
     * @return Levels
     */
    public static function relative(array $levels, ?array $reference = null, float $from = 1000, float $to = 4000): array
    {
        foreach ($levels as $input => $bands) {
            $offset = self::mean(($reference ?? $levels)[$input] ?? [], $from, $to) ?? throw new \InvalidArgumentException(\sprintf('IN%d has no band from %g to %g Hz.', $input, $from, $to));
            $levels[$input] = array_map(static fn (array $band): array => ['hz' => $band['hz'], 'label' => $band['label'], 'db' => $band['db'] - $offset, 'spread' => $band['spread']], $bands);
        }

        return $levels;
    }

    /**
     * The arithmetic mean of the band levels from $from to $to Hz, null without a band.
     *
     * @param array<array-key, array{hz: float, db: float, ...}> $bands
     */
    public static function mean(array $bands, float $from, float $to): ?float
    {
        $db = array_column(array_filter($bands, static fn (array $band): bool => self::within($band['hz'], $from, $to)), 'db');

        return [] === $db ? null : array_sum($db) / \count($db);
    }

    public static function within(float $hz, float $from, float $to): bool
    {
        return $from / self::ROOM <= $hz && $hz <= $to * self::ROOM;
    }
}
