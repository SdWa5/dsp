<?php

declare(strict_types=1);

namespace App\Tests\Stack;

use App\Stack\Stack;
use App\Stack\StackCharts;
use PHPUnit\Framework\TestCase;

/** The stack view's charts of a preset pair, as stack-report and the overview draw them. */
final class StackChartsTest extends TestCase
{
    private const PRESET = __DIR__.'/../../files/presets/2026-12-18-hall-tuned';

    public function testDrawsOneColourPerGroupOfThePresetPair(): void
    {
        $charts = StackCharts::charts(StackCharts::load(self::PRESET.'.bin', self::PRESET.'.dcx.json'));

        self::assertSame(['SKRAM', 'Flexy', 'Tops, low and high way'], array_column($charts['legend'], 'label'));
        self::assertCount(3, array_unique(array_column($charts['legend'], 'color')));
        // Top R equals Top L, so four lines are left: SKRAM, Flexy and both ways of the tops
        foreach (['magnitude', 'phase'] as $chart) {
            self::assertStringStartsWith('<svg', $charts[$chart]);
            self::assertSame(4, preg_match_all('~<path\b[^>]*stroke-width="2"~', $charts[$chart]), $chart);
        }
    }

    public function testMagnitudeEndsAtTheFloor(): void
    {
        $svg = StackCharts::charts(StackCharts::load(self::PRESET.'.bin', self::PRESET.'.dcx.json'))['magnitude'];

        preg_match_all('~<path\b[^>]*\bd="([^"]*)"[^>]*stroke-width="2"~', $svg, $paths);
        self::assertCount(4, $paths[1]);
        preg_match_all('~<text\b[^>]*\by="([\d.]+)"[^>]*>\s*([−-]?\d+)\s*</text>~u', $svg, $labels, \PREG_SET_ORDER);
        self::assertContains('-30', array_map(static fn (array $label): string => strtr($label[2], ['−' => '-']), $labels));

        $lowest = [];
        foreach ($paths[1] as $path) {
            preg_match_all('~[\d.]+[ ,]([\d.]+)~', $path, $points);
            $lowest[] = max([0.0, ...array_map(floatval(...), $points[1])]);
        }
        // All four paths leave the plot at its lower edge, none below it
        self::assertEqualsWithDelta(max($lowest), min($lowest), 0.2);
    }

    public function testATopThatDiffersIsDashed(): void
    {
        $stack = Stack::build(
            ['outputs' => [['gain' => 280], ['gain' => 270]]],
            null,
            [],
            ['out1' => 'Top L', 'out2' => 'Top R'],
        );
        $charts = StackCharts::charts($stack);

        self::assertSame([['Top L', 'line'], ['Top R', 'dash']], array_map(static fn (array $key): array => [$key['label'], $key['kind']], $charts['legend']));
        self::assertSame(1, substr_count($charts['magnitude'], 'stroke-dasharray="6 4"'));
    }

    public function testAMissingFileNamesItsPath(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot read /nonexistent/stack.bin.');

        StackCharts::load('/nonexistent/stack.bin', null);
    }
}
