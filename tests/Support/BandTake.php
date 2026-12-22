<?php

namespace App\Tests\Support;

/**
 * Take JSONs with band levels only, as measure writes them. IN6 is the reference input.
 */
final class BandTake
{
    /** Band centres as the takes store them */
    private const BANDS = ['39.8' => '40Hz', '63.1' => '63Hz', '100' => '100Hz', '794.3' => '800Hz', '1000' => '1kHz', '1995.3' => '2kHz', '3981.1' => '4kHz', '5011.9' => '5kHz'];

    /**
     * Every band at $db except those of $changes.
     *
     * @param array<array-key, float|int|null> $changes dB by band centre, null for a band without a level
     *
     * @return array<array-key, float|int|null>
     */
    public static function flat(float $db, array $changes = []): array
    {
        return array_replace(array_fill_keys(array_keys(self::BANDS), $db), $changes);
    }

    /**
     * @param array<int, array<array-key, float|int|null>> $channels levels by input
     * @param array<string, float>                         $gains    dB by output
     *
     * @return array<string, mixed>
     */
    public static function of(array $channels, ?string $calibration = null, array $gains = []): array
    {
        $stored = [];
        foreach ($channels + [6 => self::flat(0)] as $input => $levels) {
            $bands = [];
            foreach ($levels as $hz => $db) {
                $bands[] = ['hz' => (float) $hz, 'label' => self::BANDS[$hz], 'db' => $db];
            }
            $stored[$input] = ['bands' => $bands, 'calibration' => 2 === $input ? $calibration : null];
        }

        return ['reference_input' => 6, 'channels' => $stored, 'gains' => array_map(static fn (float $gain): array => ['from' => 0, 'to' => $gain], $gains)];
    }
}
