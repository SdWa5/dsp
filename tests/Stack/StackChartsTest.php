<?php

declare(strict_types=1);

namespace App\Tests\Stack;

use App\Stack\StackCharts;
use PHPUnit\Framework\TestCase;

/** The stack view's charts of a preset pair, as stack-report and the overview draw them. */
final class StackChartsTest extends TestCase
{
    private const PRESET = __DIR__.'/../../files/presets/2026-12-18-hall-tuned';

    public function testDrawsEveryLabelledPathOfThePresetPair(): void
    {
        $stack = StackCharts::load(self::PRESET.'.bin', self::PRESET.'.dcx.json');
        $charts = StackCharts::charts($stack);

        self::assertNotSame([], $stack->paths());
        self::assertSame(array_map(static fn ($path): string => $path->label, $stack->paths()), array_column($charts['legend'], 'label'));
        foreach (['magnitude', 'phase'] as $chart) {
            self::assertStringStartsWith('<svg', $charts[$chart]);
            self::assertSame(\count($stack->paths()), preg_match_all('~<path\b[^>]*stroke-width="2"~', $charts[$chart]), $chart);
        }
    }

    public function testAMissingFileNamesItsPath(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot read /nonexistent/stack.bin.');

        StackCharts::load('/nonexistent/stack.bin', null);
    }
}
