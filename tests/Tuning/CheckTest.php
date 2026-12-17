<?php

namespace App\Tests\Tuning;

use App\Measurement\Levels;
use App\Measurement\Polarity;
use App\Tests\Support\TransferFixture;
use App\Tuning\Check;
use App\Tuning\Shot;
use App\Tuning\TakeSet;
use PHPUnit\Framework\TestCase;

final class CheckTest extends TestCase
{
    /**
     * A transfer coherent between $low and $high Hz.
     */
    public function testFlagsInversionLatenessDeadWaysAndSwaps(): void
    {
        $set = new TakeSet(
            [new Shot('Out1', [8]), new Shot('Out2', [9]), new Shot('Out3', [10]), new Shot('Out4', [11])],
            [
                TransferFixture::coherent(Polarity::Normal, 100.0, 1000, 16000),
                TransferFixture::coherent(Polarity::Inverted, 100.0, 40, 1000),
                TransferFixture::coherent(Polarity::Normal, 300.0, 40, 16000),
                TransferFixture::coherent(Polarity::Normal, 100.0, 1000, 1250),
            ],
            [new Levels(-20.0, -8.0, 0, 1), new Levels(-21.0, -8.0, 0, 1), new Levels(-20.0, 0.0, 12, 1), new Levels(-45.0, -30.0, 0, 1)],
        );
        $rows = array_column(Check::report($set, ['Out1' => 'low', 'Out2' => 'high']), 'flags', 'output');

        self::assertSame(['swapped?'], $rows['Out1']);
        self::assertSame(['inverted', 'swapped?'], $rows['Out2']);
        self::assertSame(['late', 'mic clipped'], $rows['Out3']);
        self::assertSame(['dead', 'polarity unclear'], $rows['Out4']);
    }

    public function testLatenessFollowsTheFirstArrival(): void
    {
        $shots = [new Shot('Out1', [8]), new Shot('Out2', [9]), new Shot('Out3', [10])];
        $levels = [new Levels(-20.0, -8.0, 0, 1), new Levels(-20.0, -8.0, 0, 1), new Levels(-20.0, -8.0, 0, 1)];
        // 240 samples are 5 ms at 48 kHz
        $reflection = new TakeSet($shots, [
            TransferFixture::coherent(Polarity::Normal, 100.0, 40, 16000, 100),
            TransferFixture::coherent(Polarity::Normal, 100.0, 40, 16000, 100),
            TransferFixture::coherent(Polarity::Normal, 340.0, 40, 16000, 100),
        ], $levels);
        $late = new TakeSet($shots, [
            TransferFixture::coherent(Polarity::Normal, 100.0, 40, 16000, 100),
            TransferFixture::coherent(Polarity::Normal, 100.0, 40, 16000, 100),
            TransferFixture::coherent(Polarity::Normal, 340.0, 40, 16000, 340),
        ], $levels);

        self::assertSame([], array_column(Check::report($reflection), 'flags', 'output')['Out3']);
        self::assertSame(['late'], array_column(Check::report($late), 'flags', 'output')['Out3']);
    }
}
