<?php

namespace App\Event;

/**
 * Compares when the sound reached every mic with the taped distances. The differences between the mics must agree, since
 * the delay of the DSP and the interface is the same for all of them. One that does not agree is a mic at another spot
 * or a swapped cable.
 */
final class Arrivals
{
    /** Samples per ms of a take */
    private const RATE = 48;

    /**
     * Everything is relative to the first mic with a distance and a clear arrival. "offset_ms" is the delay of that mic
     * beyond its distance: DSP, interface and way inside the box.
     *
     * @param non-empty-list<array<mixed>>                                          $takes takes of one set
     * @param array{temperature_c: float, inputs: array<int, array<string, mixed>>} $spots as EventStore::spots()
     *
     * @return array{mics: array<int, array{distance_cm: float, taped_ms: float, measured_ms: float|null, spread_ms: float|null, error_ms: float|null, unclear: bool, ok: bool}>, offset_ms: float|null, ok: bool}
     */
    public static function of(array $takes, array $spots, float $limit = 0.5): array
    {
        $speed = 331.3 + 0.606 * $spots['temperature_c'];
        $mics = [];
        $first = null;
        foreach ($spots['inputs'] as $input => $spot) {
            $distance = $spot['distance_cm'] ?? null;
            if (!is_numeric($distance) || !self::recorded($takes, $input)) {
                continue;
            }
            $onsets = self::onsets($takes, $input);
            $spread = [] === $onsets ? null : max($onsets) - min($onsets);
            $mics[$input] = [
                'distance_cm' => (float) $distance,
                'taped' => $distance / 100 / $speed * 1000,
                'measured' => [] === $onsets ? null : array_sum($onsets) / \count($onsets),
                'spread' => $spread,
                'unclear' => null === $spread || $spread > $limit || \count($onsets) < \count($takes),
            ];
            if (!$mics[$input]['unclear']) {
                $first ??= $mics[$input];
            }
        }
        if (\count($mics) < 2) {
            throw new \InvalidArgumentException('Enter and save the distances of at least two mics of this set first.');
        }

        $result = [];
        foreach ($mics as $input => $mic) {
            $error = null === $first || $mic['unclear'] ? null : $mic['measured'] - $first['measured'] - ($mic['taped'] - $first['taped']);
            $result[$input] = [
                'distance_cm' => $mic['distance_cm'],
                'taped_ms' => round($mic['taped'], 2),
                'measured_ms' => self::rounded($mic['measured']),
                'spread_ms' => self::rounded($mic['spread']),
                'error_ms' => self::rounded($error),
                'unclear' => $mic['unclear'],
                'ok' => null !== $error && abs($error) <= $limit,
            ];
        }

        return [
            'mics' => $result,
            'offset_ms' => null === $first ? null : self::rounded($first['measured'] - $first['taped']),
            'ok' => !\in_array(false, array_column($result, 'ok'), true),
        ];
    }

    /**
     * @param list<array<mixed>> $takes
     */
    private static function recorded(array $takes, int $input): bool
    {
        return [] !== array_filter($takes, static fn (array $take): bool => isset($take['channels'][$input]));
    }

    /**
     * @param list<array<mixed>> $takes
     *
     * @return list<float> ms, without the takes that found no arrival
     */
    private static function onsets(array $takes, int $input): array
    {
        $onsets = [];
        foreach ($takes as $take) {
            $onset = $take['channels'][$input]['transfer']['onset'] ?? null;
            if (is_numeric($onset)) {
                $onsets[] = $onset / self::RATE;
            }
        }

        return $onsets;
    }

    private static function rounded(?float $ms): ?float
    {
        return null === $ms ? null : round($ms, 2);
    }
}
