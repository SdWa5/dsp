<?php

namespace App\Tests\Tuning\Report\Hall;

use App\Tuning\Report\Hall\HallSetNames;
use App\Tuning\Report\Hall\HallTakes;
use PHPUnit\Framework\TestCase;

final class HallSetNamesTest extends TestCase
{
    public function testEveryRepeatedSetOfTheHallHasAName(): void
    {
        $sets = array_filter(
            (new HallTakes([__DIR__.'/../../../fixtures/hall-2026-12-16']))->sets(),
            static fn (array $names, string $set): bool => $names[0] !== $set,
            \ARRAY_FILTER_USE_BOTH,
        );

        self::assertCount(24, $sets);
        foreach (array_keys($sets) as $set) {
            self::assertNotSame($set, HallSetNames::title($set));
            self::assertNotNull(HallSetNames::state($set), $set);
        }
    }

    public function testHeadingKeepsTheNameOfTheFiles(): void
    {
        self::assertSame('Tops, on stands (tops-again)', HallSetNames::heading('tops-again'));
        self::assertSame('Both SKRAM, floor spots: base and show (skram-both-floor)', HallSetNames::heading('skram-both-floor', ': base and show'));
    }

    public function testAnUnknownSetKeepsItsName(): void
    {
        self::assertSame('subs-venue', HallSetNames::title('subs-venue'));
        self::assertSame('subs-venue: base and show', HallSetNames::heading('subs-venue', ': base and show'));
        self::assertNull(HallSetNames::state('subs-venue'));
    }
}
