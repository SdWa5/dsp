<?php

namespace App\Tuning;

/**
 * Room noise around a take, to retake one that a passing noise (music, talk, typing) disturbed. A listen of a few
 * seconds is split into 0.5 s blocks and each octave keeps its loudest block, so a short burst counts in full. A
 * reading is disturbed when an octave from 250 Hz to 4 kHz lies DISTURBED_DB above the mic's floor, the per-octave
 * minimum of its quiet readings. Octave lists are those of Snr::octaves().
 */
final class RoomNoise
{
    /** Provisional: a reading this many dB above the floor in one octave is disturbed. */
    public const DISTURBED_DB = 6.0;
    public const BLOCK = 24000;
    public const FROM_HZ = 250;
    public const TO_HZ = 4000;

    /**
     * Octave levels in dBFS, per octave the loudest 0.5 s block. The first block is skipped: arecord's start can
     * click. Null when fewer than two blocks were recorded.
     *
     * @param list<float> $samples at 48 kHz
     *
     * @return list<array{hz: float, db: float}>|null
     */
    public static function octaves(array $samples): ?array
    {
        $loudest = null;
        for ($from = self::BLOCK; $from + self::BLOCK <= \count($samples); $from += self::BLOCK) {
            $block = Snr::octaves(\array_slice($samples, $from, self::BLOCK));
            $loudest = null === $loudest ? $block : array_map(static fn (array $a, array $b): array => $b['db'] > $a['db'] ? $b : $a, $loudest, $block);
        }

        return $loudest;
    }

    /**
     * The worst octave from FROM_HZ to TO_HZ of $noise above $floor, in dB; octaves the floor lacks are skipped.
     *
     * @param list<array{hz: float, db: float}> $noise
     * @param list<array{hz: float, db: float}> $floor
     *
     * @return array{db: float, hz: float}|null null without a common octave
     */
    public static function excess(array $noise, array $floor): ?array
    {
        $levels = self::byHz($floor);
        $worst = null;
        foreach ($noise as $octave) {
            $key = (int) round($octave['hz']);
            if ($octave['hz'] < self::FROM_HZ * 0.9 || $octave['hz'] > self::TO_HZ * 1.1 || !isset($levels[$key])) {
                continue;
            }
            $db = round($octave['db'] - $levels[$key], 2);
            if (null === $worst || $db > $worst['db']) {
                $worst = ['db' => $db, 'hz' => $octave['hz']];
            }
        }

        return $worst;
    }

    /**
     * The floor lowered by a quiet reading, per octave the minimum; the reading itself without a floor yet.
     *
     * @param list<array{hz: float, db: float}>|null $floor
     * @param list<array{hz: float, db: float}>      $noise
     *
     * @return list<array{hz: float, db: float}>
     */
    public static function floor(?array $floor, array $noise): array
    {
        if (null === $floor) {
            return $noise;
        }
        $levels = self::byHz($noise);

        return array_map(static function (array $octave) use ($levels): array {
            $db = $levels[(int) round($octave['hz'])] ?? $octave['db'];

            return ['hz' => $octave['hz'], 'db' => min($db, $octave['db'])];
        }, $floor);
    }

    /**
     * @param list<array{hz: float, db: float}> $octaves
     *
     * @return array<int, float> dB by rounded Hz
     */
    private static function byHz(array $octaves): array
    {
        $levels = [];
        foreach ($octaves as $octave) {
            $levels[(int) round($octave['hz'])] = $octave['db'];
        }

        return $levels;
    }
}
