<?php

namespace App\Tests\Support;

use App\Measurement\Polarity;
use App\Measurement\Transfer;

/**
 * Synthetic transfers for tests: coherent and flat at 0 dB between two frequencies, dead outside.
 */
final class TransferFixture
{
    public static function coherent(Polarity $polarity, float $delay, float $low, float $high, ?int $onset = null): Transfer
    {
        $bands = [];
        foreach ([20, 25, 31.5, 40, 50, 63, 80, 100, 125, 160, 200, 250, 315, 400, 500, 630, 800, 1000, 1250, 1600, 2000, 2500, 3150, 4000, 5000, 6300, 8000, 10000, 12500, 16000, 20000] as $hz) {
            $inside = $hz >= $low && $hz <= $high;
            $bands[] = ['hz' => (float) $hz, 'label' => $hz.'Hz', 'db' => $inside ? 0.0 : -40.0, 'phase' => null, 'coherence' => $inside ? 0.99 : 0.1];
        }

        return new Transfer(48000, (int) $delay, $delay, $delay, $polarity, Polarity::Inverted === $polarity ? 180.0 : 0.0, 40.0, 16, [0.0, 2.93], [0.0, 0.0], [0.0, 0.0], [1.0, 1.0], $bands, [], $onset);
    }
}
