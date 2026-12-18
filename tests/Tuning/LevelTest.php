<?php

namespace App\Tests\Tuning;

use App\Filter\Chain;
use App\Measurement\Response;
use App\Tuning\Equalise;
use App\Tuning\Level;
use PHPUnit\Framework\TestCase;

final class LevelTest extends TestCase
{
    private static function flat(float $db): Response
    {
        $grid = Response::grid();

        return new Response($grid, array_fill(0, \count($grid), $db));
    }

    public function testClampsAboveMute(): void
    {
        $state = ['outputs' => [1 => ['gain' => 280, 'comp' => ['ratio' => 1]]]];
        $level = Level::propose(self::flat(0.0), self::flat(80.0), [200.0, 2000.0], [200.0, 2000.0], 0.0, $state, [9]);

        // Raw 0 is -60 dB and mutes, so the quietest gain is raw 1, -59.5 dB
        self::assertSame(1, $level['after']['outputs.1.gain']);
        self::assertCount(1, $level['warnings']);
    }

    public function testNamesAnExaggeratedGainAtRatioOne(): void
    {
        $state = ['outputs' => [1 => ['gain' => 220, 'comp' => ['ratio' => 0]]]];
        self::assertCount(1, Level::exaggerated($state, [9]));

        $state['outputs'][1]['comp']['ratio'] = 1;
        self::assertSame([], Level::exaggerated($state, [9]));
    }

    /**
     * Two sub groups behind LK-24 low passes at 185 Hz, B 1.5 dB quieter, B coherent further up into its slope.
     */
    public function testTwoSubGroupsCompareTheSharedBand(): void
    {
        $filters = [
            2 => ['hpf' => ['freq' => 0, 'slope' => 10], 'lpf' => ['freq' => 97, 'slope' => 10], 'gain' => 220, 'comp' => ['ratio' => 1]],
            3 => ['hpf' => ['freq' => 25, 'slope' => 10], 'lpf' => ['freq' => 97, 'slope' => 10], 'gain' => 220, 'comp' => ['ratio' => 1]],
        ];
        $state = ['outputs' => $filters];
        $lpf = Chain::output(['lpf' => $filters[2]['lpf']]);
        $grid = Response::grid();
        $a = new Response($grid, array_map(static fn (float $f): float => $lpf->db($f), $grid));
        $b = $a->shift(-1.5);

        [$rangeA, $rangeB] = Level::ranges(
            Equalise::clip([28.0, 355.0], Equalise::passband($state, [10]), 'skram'),
            Equalise::clip([28.2, 562.6], Equalise::passband($state, [11]), 'flexy'),
        );
        self::assertSame($rangeA, $rangeB);
        self::assertEqualsWithDelta(35.1, $rangeB[0], 0.05);
        self::assertEqualsWithDelta(185.1, $rangeB[1], 0.05);
        self::assertEqualsWithDelta(1.5, Level::propose($a, $b, $rangeA, $rangeB, 0.0, $state, [11])['change'], 0.1);

        // Each over its own coherent range, as in 1.72.0, the slope of B counted far more
        self::assertGreaterThan(3.0, Level::propose($a, $b, [28.0, 355.0], [28.2, 562.6], 0.0, $state, [11])['change']);
    }

    public function testSubsAgainstTopsKeepTheirOwnRanges(): void
    {
        self::assertSame([[28.0, 185.1], [150.0, 16000.0]], Level::ranges([28.0, 185.1], [150.0, 16000.0]));
    }
}
