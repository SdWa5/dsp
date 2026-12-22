<?php

namespace App\Measurement;

/**
 * Whether the takes of a set agree: per mic the largest difference between two takes in a third-octave band the
 * mic heard well, against the reference input, so that a change of the generator or the interface cancels.
 */
final class Agreement
{
    private const FROM = 40.0;
    private const TO = 16000.0;
    /** The exact centre of a band lies within this factor of its name */
    private const CENTRE = 1.06;
    /** Bands further below the loudest one hold more room noise than signal */
    private const RANGE = 12.0;

    /**
     * @param array<mixed> $takes decoded JSON files of takes, see Measurer::json()
     * @param float        $limit dB
     *
     * @return array{accepted: bool, inputs: array<int, array{spread: float, band: string, accepted: bool}>}
     */
    public static function of(array $takes, float $limit = 1.0): array
    {
        if (\count($takes) < 2) {
            throw new \InvalidArgumentException('Two takes are needed to compare them.');
        }
        $bands = $references = [];
        foreach (array_values($takes) as $i => $take) {
            $reference = \is_array($take) ? $take['reference_input'] ?? null : null;
            if (!\is_int($reference) || !\is_array($take['channels'] ?? null)) {
                throw new \InvalidArgumentException('Takes without a reference input cannot be compared.');
            }
            foreach (self::levels($take['channels'][$reference] ?? null) as $label => ['db' => $db]) {
                $references[$i][$label] = $db;
            }
            foreach ($take['channels'] as $input => $channel) {
                if ($input !== $reference) {
                    $bands[(int) $input][$i] = self::levels($channel);
                }
            }
        }
        $inputs = [];
        foreach ($bands as $input => $levels) {
            $inputs[$input] = self::input($levels, $references, \count($takes), $limit);
        }
        ksort($inputs);

        return ['accepted' => [] !== $inputs && !\in_array(false, array_column($inputs, 'accepted'), true), 'inputs' => $inputs];
    }

    /**
     * What a person reads: "accepted", or each mic that failed with its worst band.
     *
     * @param array{accepted: bool, inputs: array<int, array{spread: float, band: string, accepted: bool}>} $agreement
     */
    public static function text(array $agreement): string
    {
        if ($agreement['accepted']) {
            return 'accepted';
        }
        $failed = [];
        foreach ($agreement['inputs'] as $input => ['spread' => $spread, 'band' => $band, 'accepted' => $accepted]) {
            if (!$accepted) {
                $failed[] = \sprintf('IN%d %.2f dB at %s', $input, $spread, $band);
            }
        }

        return 'not accepted: '.implode(', ', $failed);
    }

    /**
     * The name of a band with a space before its unit, "50 Hz" for "50Hz".
     */
    public static function band(string $label): string
    {
        return (string) preg_replace('/(?<=\d)(?=k?Hz$)/', ' ', $label);
    }

    /**
     * @param array<int, array<string, array{hz: float, db: float}>> $takes      bands by take
     * @param array<int, array<string, float>>                       $references reference levels by take
     *
     * @return array{spread: float, band: string, accepted: bool}
     */
    private static function input(array $takes, array $references, int $count, float $limit): array
    {
        $means = [];
        $silent = null;
        foreach ($takes[array_key_first($takes)] ?? [] as $label => ['hz' => $hz]) {
            if ($hz < self::FROM / self::CENTRE || $hz > self::TO * self::CENTRE) {
                continue;
            }
            $levels = array_column(array_column($takes, $label), 'db');
            if ([] === $levels || \count($levels) !== $count || min($levels) <= Levels::FLOOR) {
                $silent ??= $label;
                continue;
            }
            $means[$label] = array_sum($levels) / $count;
        }
        $worst = ['spread' => 0.0, 'band' => $silent ?? ''];
        foreach ($means as $label => $mean) {
            if ($mean < max($means) - self::RANGE) {
                continue;
            }
            $low = \INF;
            $high = -\INF;
            foreach ($takes as $i => $levels) {
                $relative = $levels[$label]['db'] - ($references[$i][$label] ?? Levels::FLOOR);
                $low = min($low, $relative);
                $high = max($high, $relative);
            }
            $spread = $high - $low;
            if (null === $silent && $spread >= $worst['spread']) {
                $worst = ['spread' => $spread, 'band' => $label];
            }
        }

        return ['spread' => round($worst['spread'], 2), 'band' => $worst['band'], 'accepted' => null === $silent && [] !== $means && $worst['spread'] <= $limit];
    }

    /**
     * @return array<string, array{hz: float, db: float}> by band name
     */
    private static function levels(mixed $channel): array
    {
        $levels = [];
        foreach (\is_array($channel) && \is_array($channel['bands'] ?? null) ? $channel['bands'] : [] as $band) {
            if (\is_array($band) && is_numeric($band['hz'] ?? null) && is_numeric($band['db'] ?? null)) {
                $levels[self::band((string) ($band['label'] ?? $band['hz']))] = ['hz' => (float) $band['hz'], 'db' => (float) $band['db']];
            }
        }

        return $levels;
    }
}
