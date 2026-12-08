<?php

namespace App\Tests\Tuning;

use App\Measurement\Levels;
use App\Measurement\Polarity;
use App\Measurement\Transfer;
use App\Tuning\Check;
use App\Tuning\Shot;
use App\Tuning\TakeSet;
use PHPUnit\Framework\TestCase;

final class CheckTest extends TestCase
{
    /**
     * A transfer coherent between $low and $high Hz.
     */
    private static function transfer(Polarity $polarity, float $delay, float $low, float $high, ?int $onset = null): Transfer
    {
        $bands = [];
        foreach ([20, 25, 31.5, 40, 50, 63, 80, 100, 125, 160, 200, 250, 315, 400, 500, 630, 800, 1000, 1250, 1600, 2000, 2500, 3150, 4000, 5000, 6300, 8000, 10000, 12500, 16000, 20000] as $hz) {
            $inside = $hz >= $low && $hz <= $high;
            $bands[] = ['hz' => (float) $hz, 'label' => $hz.'Hz', 'db' => $inside ? 0.0 : -40.0, 'phase' => null, 'coherence' => $inside ? 0.99 : 0.1];
        }

        return new Transfer(48000, (int) $delay, $delay, $delay, $polarity, Polarity::Inverted === $polarity ? 180.0 : 0.0, 40.0, 16, [0.0, 2.93], [0.0, 0.0], [0.0, 0.0], [1.0, 1.0], $bands, [], $onset);
    }

    public function testFlagsInversionLatenessDeadWaysAndSwaps(): void
    {
        $set = new TakeSet(
            [new Shot('Out1', [8]), new Shot('Out2', [9]), new Shot('Out3', [10]), new Shot('Out4', [11])],
            [
                self::transfer(Polarity::Normal, 100.0, 1000, 16000),
                self::transfer(Polarity::Inverted, 100.0, 40, 1000),
                self::transfer(Polarity::Normal, 300.0, 40, 16000),
                self::transfer(Polarity::Normal, 100.0, 1000, 1250),
            ],
            [new Levels(-20.0, -8.0, 0, 1), new Levels(-21.0, -8.0, 0, 1), new Levels(-20.0, -8.0, 0, 1), new Levels(-45.0, -30.0, 0, 1)],
        );
        $rows = array_column(Check::report($set, ['Out1' => 'low', 'Out2' => 'high']), 'flags', 'output');

        self::assertSame(['swapped?'], $rows['Out1']);
        self::assertSame(['inverted', 'swapped?'], $rows['Out2']);
        self::assertSame(['late'], $rows['Out3']);
        self::assertSame(['dead', 'polarity unclear'], $rows['Out4']);
    }

    public function testLatenessFollowsTheFirstArrival(): void
    {
        $shots = [new Shot('Out1', [8]), new Shot('Out2', [9]), new Shot('Out3', [10])];
        $levels = [new Levels(-20.0, -8.0, 0, 1), new Levels(-20.0, -8.0, 0, 1), new Levels(-20.0, -8.0, 0, 1)];
        // 240 samples are 5 ms at 48 kHz
        $reflection = new TakeSet($shots, [
            self::transfer(Polarity::Normal, 100.0, 40, 16000, 100),
            self::transfer(Polarity::Normal, 100.0, 40, 16000, 100),
            self::transfer(Polarity::Normal, 340.0, 40, 16000, 100),
        ], $levels);
        $late = new TakeSet($shots, [
            self::transfer(Polarity::Normal, 100.0, 40, 16000, 100),
            self::transfer(Polarity::Normal, 100.0, 40, 16000, 100),
            self::transfer(Polarity::Normal, 340.0, 40, 16000, 340),
        ], $levels);

        self::assertSame([], array_column(Check::report($reflection), 'flags', 'output')['Out3']);
        self::assertSame(['late'], array_column(Check::report($late), 'flags', 'output')['Out3']);
    }
}
