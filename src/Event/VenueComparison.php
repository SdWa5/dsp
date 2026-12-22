<?php

namespace App\Event;

/**
 * The venue beside a reference, such as the tuned stack in the hall or the same rig before a change, spot by spot. Both
 * sides are BandLevels::relative().
 *
 * @phpstan-import-type Levels from BandLevels
 */
final class VenueComparison
{
    /**
     * Differences are venue minus reference. "sub" is 50 to 100 Hz over 1 to 4 kHz, "rms" covers 40 Hz to 16 kHz.
     *
     * @param Levels          $venue
     * @param Levels          $reference
     * @param array<int, int> $pairs     input of the reference at the spot of each input of the venue, the same by default
     *
     * @return array{bands: list<array{hz: float, label: string, spots: array<int, array{venue: float|null, reference: float|null, difference: float|null}>, mean: float|null}>, sub: array<int, array{venue: float|null, reference: float|null, difference: float|null}>, rms: float|null, pairs: array<int, int>}
     */
    public static function of(array $venue, array $reference, array $pairs = []): array
    {
        $partners = $sub = $keys = [];
        foreach ($venue as $input => $levels) {
            $partner = $partners[$input] = $pairs[$input] ?? $input;
            if (!isset($reference[$partner])) {
                throw new \InvalidArgumentException(\sprintf('The reference has no IN%d for the spot of IN%d.', $partner, $input));
            }
            $sub[$input] = self::spot(self::ratio($levels), self::ratio($reference[$partner]));
            $keys += $levels;
        }
        ksort($keys, \SORT_NUMERIC);
        $bands = $squares = [];
        foreach ($keys as $key => ['hz' => $hz, 'label' => $label]) {
            $spots = [];
            foreach ($partners as $input => $partner) {
                $spots[$input] = self::spot($venue[$input][$key]['db'] ?? null, $reference[$partner][$key]['db'] ?? null);
            }
            $differences = array_filter(array_column($spots, 'difference'), static fn (?float $db): bool => null !== $db);
            if (BandLevels::within($hz, 40, 16000)) {
                array_push($squares, ...array_map(static fn (float $db): float => $db ** 2, array_values($differences)));
            }
            $bands[] = ['hz' => $hz, 'label' => $label, 'spots' => $spots, 'mean' => [] === $differences ? null : array_sum($differences) / \count($differences)];
        }

        return ['bands' => $bands, 'sub' => $sub, 'rms' => [] === $squares ? null : sqrt(array_sum($squares) / \count($squares)), 'pairs' => $partners];
    }

    /**
     * The reference as a target curve for TargetCurve::parse('file:…'): the mean over the mics per band, smoothed over
     * three bands.
     *
     * @param Levels $reference
     */
    public static function target(array $reference, string $comment): string
    {
        $bands = [];
        foreach ($reference as $levels) {
            foreach ($levels as $key => ['db' => $db]) {
                $bands[$key][] = $db;
            }
        }
        ksort($bands, \SORT_NUMERIC);
        $means = array_map(static fn (array $db): float => array_sum($db) / \count($db), array_values($bands));
        $lines = ['# '.str_replace("\n", ' ', $comment)];
        foreach (array_keys($bands) as $i => $hz) {
            $near = \array_slice($means, max(0, $i - 1), 0 === $i ? 2 : 3);
            $lines[] = \sprintf('%s %.2F', $hz, array_sum($near) / \count($near));
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param array<array-key, array{hz: float, label: string, db: float, spread: float}> $levels
     */
    private static function ratio(array $levels): ?float
    {
        $low = BandLevels::mean($levels, 50, 100);
        $high = BandLevels::mean($levels, 1000, 4000);

        return null === $low || null === $high ? null : $low - $high;
    }

    /**
     * @return array{venue: float|null, reference: float|null, difference: float|null}
     */
    private static function spot(?float $venue, ?float $reference): array
    {
        return ['venue' => $venue, 'reference' => $reference, 'difference' => null === $venue || null === $reference ? null : $venue - $reference];
    }
}
