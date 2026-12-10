<?php

namespace App\Tests\Measurement;

use App\Measurement\DelaySearch;
use PHPUnit\Framework\TestCase;

final class DelaySearchTest extends TestCase
{
    public function testFindsTheDelayAcrossTheRange(): void
    {
        $length = DelaySearch::SPAN + DelaySearch::RANGE;
        $signal = self::noise($length + 16384);
        foreach ([0, 140, 7700, 16000] as $delay) {
            // The mic hears the reference $delay frames later
            $reference = \array_slice($signal, \count($signal) - $length);
            $mic = \array_slice($signal, \count($signal) - DelaySearch::SPAN - $delay, DelaySearch::SPAN);

            self::assertSame(['delay' => $delay, 'polarity' => 1], DelaySearch::find($mic, $reference), (string) $delay);
        }
    }

    public function testAnInvertedMicHasNegativePolarity(): void
    {
        $length = DelaySearch::SPAN + DelaySearch::RANGE;
        $reference = self::noise($length);
        $mic = array_map(static fn (float $v): float => -0.5 * $v, \array_slice($reference, $length - DelaySearch::SPAN - 300, DelaySearch::SPAN));

        self::assertSame(['delay' => 300, 'polarity' => -1], DelaySearch::find($mic, $reference));
    }

    public function testSilenceAndWrongLengthsFindNothing(): void
    {
        self::assertNull(DelaySearch::find(array_fill(0, DelaySearch::SPAN, 0.0), array_fill(0, DelaySearch::SPAN + DelaySearch::RANGE, 0.0)));
        self::assertNull(DelaySearch::find([0.1], self::noise(DelaySearch::SPAN + DelaySearch::RANGE)));
    }

    /**
     * @return list<float>
     */
    private static function noise(int $n): array
    {
        mt_srand(11);

        return array_map(static fn (): float => mt_rand() / mt_getrandmax() - 0.5, range(1, $n));
    }
}
