<?php

namespace App\Tests\Event;

use App\AutoEq\TargetCurve;
use App\Event\BandLevels;
use App\Event\VenueComparison;
use App\Tests\Support\BandTake;
use PHPUnit\Framework\TestCase;

final class VenueComparisonTest extends TestCase
{
    public function testPairsTheSpotsAndComparesTheSubs(): void
    {
        $venue = BandLevels::of([BandTake::of([1 => BandTake::flat(0, ['63.1' => 6, '100' => 4]), 2 => BandTake::flat(0, ['63.1' => 3, '100' => null])])]);
        $reference = BandLevels::of([BandTake::of([1 => BandTake::flat(0), 3 => BandTake::flat(0, ['63.1' => 5])])]);

        $comparison = VenueComparison::of($venue, $reference, [2 => 3]);

        self::assertSame([1 => 1, 2 => 3], $comparison['pairs']);
        $bands = array_column($comparison['bands'], null, 'label');
        self::assertSame(['venue' => 3.0, 'reference' => 5.0, 'difference' => -2.0], array_map(static fn (?float $db): float => round((float) $db, 6), $bands['63Hz']['spots'][2]));
        self::assertEqualsWithDelta(2.0, $bands['63Hz']['mean'], 1e-6);
        self::assertNull($bands['100Hz']['spots'][2]['difference']);
        self::assertEqualsWithDelta(4.0, $bands['100Hz']['mean'], 1e-6);
        self::assertEqualsWithDelta(5.0, $comparison['sub'][1]['difference'], 1e-6);
        // 15 differences from 40 Hz: 6, 4 and -2 dB, the others 0
        self::assertEqualsWithDelta(sqrt((36 + 16 + 4) / 15), $comparison['rms'], 1e-6);

        $this->expectExceptionMessage('The reference has no IN2 for the spot of IN2.');
        VenueComparison::of($venue, $reference);
    }

    public function testTheTargetIsTheSmoothedMeanAndParses(): void
    {
        $reference = BandLevels::of([BandTake::of([1 => BandTake::flat(0, ['63.1' => 8]), 2 => BandTake::flat(0, ['63.1' => 4])])]);

        $text = VenueComparison::target($reference, 'stack-final');

        self::assertStringStartsWith("# stack-final\n39.8 3.00\n63.1 2.00\n100 2.00\n794.3 0.00\n", $text);
        $file = (string) tempnam(sys_get_temp_dir(), 'target');
        try {
            file_put_contents($file, $text);
            TargetCurve::parse('file:'.$file);
        } finally {
            unlink($file);
        }
    }
}
