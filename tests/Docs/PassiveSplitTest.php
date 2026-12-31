<?php

declare(strict_types=1);

namespace App\Tests\Docs;

use App\Docs\PassiveSplit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PassiveSplitTest extends TestCase
{
    private const BANDS = [3162, 3981, 5012, 6310, 7943, 10000, 12589, 15849];

    #[DataProvider('changes')]
    public function testTheDesignLeavesTheMidsAndGivesTheTrebleItsPadBack(float $hz, float $louder, float $expected): void
    {
        self::assertEqualsWithDelta($expected, PassiveSplit::change($hz, $louder), 0.01);
    }

    /**
     * @return iterable<string, array{float, float, float}>
     */
    public static function changes(): iterable
    {
        yield 'mids' => [1000, 0, 0.0];
        yield 'half of each way at the crossover' => [6500, 0, 1.82];
        yield 'a quieter treble counts less there' => [6500, -5, 0.78];
        yield 'top' => [65000, 0, 5.0];
    }

    public function testTheEarlierBoardChangesNothing(): void
    {
        self::assertEqualsWithDelta(0, PassiveSplit::change(8000, 3, pad: PassiveSplit::FORMER_PAD), 1e-9);
    }

    public function testAPadOnTheMidsLeavesTheTreble(): void
    {
        self::assertEqualsWithDelta(-3, PassiveSplit::change(500, 0, pad: -3), 0.01);
        self::assertEqualsWithDelta(5, PassiveSplit::change(65000, 0, pad: -3), 0.01);
    }

    #[DataProvider('boards')]
    public function testTheBoardBehindATargetIsFoundAgain(float $split, float $pad, float $louder): void
    {
        $measured = array_fill_keys(self::BANDS, -3.0);
        $target = [];
        foreach ($measured as $hz => $db) {
            $target[$hz] = $db + PassiveSplit::change($hz, $louder, $split, $pad) + 2;
        }

        $best = PassiveSplit::best($measured, $target, $louder);

        self::assertSame([$split, $pad], [(float) $best['split'], (float) $best['pad']]);
        self::assertEqualsWithDelta(0, $best['deviation'], 1e-6);
        self::assertEqualsWithDelta(2, $best['gain'], 1e-6);
    }

    /**
     * @return iterable<string, array{float, float, float}>
     */
    public static function boards(): iterable
    {
        yield 'pad on HF' => [8000, 2, 5];
        yield 'pad on MF' => [5000, -3.5, -2];
    }

    public function testATargetWithoutACommonFrequencyIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        PassiveSplit::rate([5012 => 0.0], [6310 => 0.0], 0);
    }
}
