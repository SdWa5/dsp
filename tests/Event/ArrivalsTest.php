<?php

namespace App\Tests\Event;

use App\Event\Arrivals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The onsets are those of the tops of 2026-12-19. The distances are calculated back from them, since no taped ones exist.
 */
final class ArrivalsTest extends TestCase
{
    private const ONSETS = [1 => 1182, 2 => 1081, 3 => 1744];

    /**
     * @param array<int, int|null> $onsets samples by input
     *
     * @return array<string, mixed>
     */
    private static function take(array $onsets): array
    {
        return ['channels' => array_map(static fn (?int $onset): array => ['transfer' => ['onset' => $onset]], $onsets) + [6 => ['transfer' => null]]];
    }

    /**
     * @param array<int, float|null> $distances cm by input
     *
     * @return array{temperature_c: float, inputs: array<int, array<string, mixed>>}
     */
    private static function spots(array $distances = [1 => 516.0, 2 => 444.0, 3 => 918.0]): array
    {
        return ['temperature_c' => 20.0, 'inputs' => array_map(static fn (?float $cm): array => ['distance_cm' => $cm], $distances)];
    }

    public function testMicsAtTheirSpotsAgree(): void
    {
        $result = Arrivals::of([self::take(self::ONSETS), self::take(self::ONSETS)], self::spots());

        self::assertTrue($result['ok']);
        self::assertEqualsWithDelta(9.6, $result['offset_ms'], 0.05);
        self::assertSame([24.63, 22.52, 36.33], array_column($result['mics'], 'measured_ms'));
        foreach ($result['mics'] as $mic) {
            self::assertEqualsWithDelta(0, $mic['error_ms'], 0.05);
            self::assertSame(0.0, $mic['spread_ms']);
        }
    }

    public function testSwappedMicsFail(): void
    {
        $result = Arrivals::of([self::take([1 => 1182, 2 => 1744, 3 => 1081])], self::spots());

        self::assertFalse($result['ok']);
        self::assertSame([1 => true, 2 => false, 3 => false], array_map(static fn (array $mic): bool => $mic['ok'], $result['mics']));
        self::assertEqualsWithDelta(13.8, $result['mics'][2]['error_ms'], 0.05);
    }

    /**
     * @param non-empty-list<array<string, mixed>> $takes
     */
    #[DataProvider('unclearTakes')]
    public function testAnUnclearArrivalIsNeverOk(array $takes): void
    {
        $result = Arrivals::of($takes, self::spots());

        self::assertFalse($result['ok']);
        self::assertTrue($result['mics'][1]['unclear']);
        self::assertFalse($result['mics'][1]['ok']);
        self::assertNull($result['mics'][1]['error_ms']);
        // The others are held against the next clear mic
        self::assertTrue($result['mics'][2]['ok']);
        self::assertTrue($result['mics'][3]['ok']);
    }

    /**
     * @return iterable<string, array{non-empty-list<array<string, mixed>>}>
     */
    public static function unclearTakes(): iterable
    {
        yield 'no arrival' => [[self::take([1 => null] + self::ONSETS)]];
        yield 'no arrival in one take' => [[self::take(self::ONSETS), self::take([1 => null] + self::ONSETS)]];
        yield 'takes 0.6 ms apart' => [[self::take(self::ONSETS), self::take([1 => 1211] + self::ONSETS)]];
    }

    public function testNoClearMicLeavesNothingToCompare(): void
    {
        $result = Arrivals::of([self::take([1 => null, 2 => null, 3 => null])], self::spots());

        self::assertFalse($result['ok']);
        self::assertNull($result['offset_ms']);
    }

    public function testTwoMicsNeedADistance(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Arrivals::of([self::take(self::ONSETS)], self::spots([1 => 516.0, 2 => null, 4 => 500.0]));
    }
}
