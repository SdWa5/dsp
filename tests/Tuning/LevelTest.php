<?php

namespace App\Tests\Tuning;

use App\Measurement\Response;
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
}
