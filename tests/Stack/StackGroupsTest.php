<?php

declare(strict_types=1);

namespace App\Tests\Stack;

use App\Stack\Stack;
use App\Stack\StackCharts;
use App\Stack\StackGroups;
use PHPUnit\Framework\TestCase;

/** The settings per speaker group of the committed preset pairs, and what one pair changes against the other. */
final class StackGroupsTest extends TestCase
{
    private const HALL = '2026-12-18-hall-tuned';
    private const KRAMPUSTEK = '2026-12-19-krampustek';

    public function testOneRowPerGroupWithTheTopsJoined(): void
    {
        $rows = array_column(StackGroups::rows(self::stack(self::HALL)), null, 'group');

        self::assertSame(['SKRAM', 'Flexy', 'Tops, low way', 'Tops, high way'], array_keys($rows));
        self::assertSame(['6.29 ms', 'Normal', 'Limit at 11.5 dB', '8x8 OUT3'], self::cells($rows['SKRAM'], 'delay', 'polarity', 'limiter', 'output'));
        self::assertSame('Inverted', $rows['Flexy']['polarity']);
        // one notation for the filters of both devices
        self::assertSame(['LR24 at 35.1 Hz', 'LR24 at 185.1 Hz'], self::cells($rows['Flexy'], 'hpf', 'lpf'));
        self::assertSame(['LR24 at 184 Hz', 'LR24 at 2510 Hz'], self::cells($rows['Tops, low way'], 'hpf', 'lpf'));
        self::assertStringContainsString('at 103.9 Hz, -6 dB', $rows['Flexy']['eq']);
        self::assertSame(
            ['0 dB', '8.00 ms', '-9 dB, release 201 ms', 'Top L 8x8 OUT5 to DCX OUT1 · Top R 8x8 OUT6 to DCX OUT3'],
            self::cells($rows['Tops, low way'], 'gain', 'delay', 'limiter', 'output'),
        );
        self::assertSame(['-3.2 dB', '8.00 ms', '-10.3 dB, release 119 ms'], self::cells($rows['Tops, high way'], 'gain', 'delay', 'limiter'));
        self::assertStringNotContainsString('Bypass', implode(' ', array_merge(...array_map(array_values(...), array_values($rows)))));
    }

    public function testTopsThatDifferKeepTheirRows(): void
    {
        $stack = Stack::build(
            ['outputs' => [['gain' => 280], ['gain' => 270], ['gain' => 280]]],
            null,
            [],
            ['out1' => 'Top L', 'out2' => 'Top R', 'out3' => 'SKRAM'],
        );

        self::assertSame(['Top L', 'Top R', 'SKRAM'], array_column(StackGroups::rows($stack), 'group'));
    }

    public function testChangesAtKrampustek(): void
    {
        $changes = [];
        foreach (StackGroups::changes(self::stack(self::HALL), self::stack(self::KRAMPUSTEK)) as $change) {
            $changes[$change['group'].', '.$change['setting']] = [$change['from'], $change['to']];
        }

        self::assertSame(
            ['SKRAM, EQ', 'Flexy, EQ', 'Tops, low way, Gain', 'Tops, low way, Output', 'Tops, high way, Gain', 'Tops, high way, Output'],
            array_keys($changes),
        );
        self::assertStringContainsString('at 161.2 Hz, -4 dB', $changes['SKRAM, EQ'][1]);
        self::assertStringContainsString('at 161.2 Hz, -4 dB', $changes['Flexy, EQ'][1]);
        self::assertSame(['0 dB', '3 dB'], $changes['Tops, low way, Gain']);
        self::assertSame(['-3.2 dB', '-0.2 dB'], $changes['Tops, high way, Gain']);
        self::assertSame(
            ['Top L 8x8 OUT5 to DCX OUT1 · Top R 8x8 OUT6 to DCX OUT3', 'Top L 8x8 OUT5 to DCX OUT3 · Top R 8x8 OUT6 to DCX OUT1'],
            $changes['Tops, low way, Output'],
        );
    }

    public function testAPairDoesNotDifferFromItself(): void
    {
        self::assertSame([], StackGroups::changes(self::stack(self::HALL), self::stack(self::HALL)));
    }

    /**
     * @param array<string, string> $row
     *
     * @return list<string>
     */
    private static function cells(array $row, string ...$keys): array
    {
        return array_map(static fn (string $key): string => $row[$key], array_values($keys));
    }

    private static function stack(string $pair): Stack
    {
        $base = \dirname(__DIR__, 2).'/files/presets/'.$pair;

        return StackCharts::load($base.'.bin', $base.'.dcx.json');
    }
}
