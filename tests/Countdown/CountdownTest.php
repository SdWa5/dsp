<?php

namespace App\Tests\Countdown;

use App\Countdown\Countdown;
use App\Countdown\CountdownSettings;
use PHPUnit\Framework\TestCase;

final class CountdownTest extends TestCase
{
    public function testThirtySecondsFollowTheHallScript(): void
    {
        // tools/hall/countdown.sh: a chime, then gaps of 15, 8, 4, 2 and 1 s; the 1st, 4th and last chime loud
        self::assertSame([
            ['remaining' => 30, 'loud' => true],
            ['remaining' => 15, 'loud' => false],
            ['remaining' => 7, 'loud' => false],
            ['remaining' => 3, 'loud' => true],
            ['remaining' => 1, 'loud' => false],
            ['remaining' => 0, 'loud' => true],
        ], Countdown::schedule(30, CountdownSettings::GAPS));
    }

    public function testALongerLeadRepeatsTheFirstGapAndAShorterOneStartsLaterInThePattern(): void
    {
        self::assertSame([60, 45, 30, 15, 7, 3, 1, 0], array_column(Countdown::schedule(60, CountdownSettings::GAPS), 'remaining'));
        self::assertSame([20, 15, 7, 3, 1, 0], array_column(Countdown::schedule(20, CountdownSettings::GAPS), 'remaining'));
        self::assertSame([5, 3, 1, 0], array_column(Countdown::schedule(5, CountdownSettings::GAPS), 'remaining'));
        self::assertSame([['remaining' => 1, 'loud' => true], ['remaining' => 0, 'loud' => true]], Countdown::schedule(1, CountdownSettings::GAPS));
        self::assertSame([10, 5, 0], array_column(Countdown::schedule(10, [5]), 'remaining'));
        self::assertSame([], Countdown::schedule(0, CountdownSettings::GAPS));
    }

    public function testRunChimesOnTimeAndReturnsAtTheStart(): void
    {
        $now = 100.0;
        $log = [];
        $countdown = new Countdown(
            static function (?int $remaining, bool $loud) use (&$log, &$now): void {
                $log[] = \sprintf('%s %s at %.1f', $loud ? 'loud' : 'quiet', $remaining, $now - 100.0);
                // A chime takes its own time, which the waits make up for
                $now += 0.6;
            },
            static function (float $seconds) use (&$now): void {
                $now += $seconds;
            },
            static function () use (&$now): float {
                return $now;
            },
        );

        $countdown->run(30, CountdownSettings::GAPS);

        self::assertSame(['loud 30 at 0.0', 'quiet 15 at 15.0', 'quiet 7 at 23.0', 'loud 3 at 27.0', 'quiet 1 at 29.0', 'loud 0 at 30.0'], $log);
    }

    public function testTheEndIsTwoLoudChimesASecondApart(): void
    {
        $log = [];
        $countdown = new Countdown(
            static function (?int $remaining, bool $loud) use (&$log): void {
                $log[] = [$remaining, $loud];
            },
            static function (float $seconds) use (&$log): void {
                $log[] = $seconds;
            },
            static fn (): float => 0.0,
        );

        $countdown->end();

        self::assertSame([[null, true], 1.0, [null, true]], $log);
    }
}
