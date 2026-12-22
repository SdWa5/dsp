<?php

namespace App\Tests\Tuning;

use App\Tuning\HallOverview;
use App\Tuning\Report\Hall\DelaysSection;
use App\Tuning\Report\Hall\StackPartsSection;
use PHPUnit\Framework\TestCase;

/**
 * The overview's steps: runbook order, the chart of a step found by panel id and linked to its section, the stack
 * chart linked to the Settings tab, and the notes for a missing chart and for another show base.
 */
final class HallOverviewTest extends TestCase
{
    public function testStepsTakeTheirChartsFromTheSections(): void
    {
        $steps = (new HallOverview(self::sections(), self::stack(), StackPartsSection::SHOW_BASE))->steps();

        self::assertSame(
            ['Mic match', 'Preset pair', 'tune start and tune check', 'EQ per group: skipped with the stack as in the hall', 'align and phase of the subs: skipped with the stack as in the hall', 'Tops delay: skipped with the stack as in the hall', 'Sub level by hand', 'Room EQ (system)', 'verify', 'Store'],
            array_column($steps, 'title'),
        );
        $charts = array_values(array_filter(array_column($steps, 'chart')));
        self::assertCount(5, $charts);
        self::assertSame(
            ['stack.html', 'hall-sessions.html#'.StackPartsSection::GROUPS, 'hall-sessions.html#'.DelaysSection::PAIR_LOSS, 'hall-sessions.html#'.DelaysSection::TOP_LOSS, 'hall-sessions.html#'.StackPartsSection::WIZARD],
            array_column($charts, 'href'),
        );
        self::assertSame('<svg>magnitude</svg>', $charts[0]['svg']);
        self::assertSame('Hall sessions, section 2. Groups alone and the stack, measured', $charts[1]['link']);
        self::assertSame('Hall sessions, section 3. Delays', $charts[2]['link']);
        self::assertSame('read groups', $charts[1]['read']);
        self::assertStringContainsString('2026-12-18-hall-tuned', $steps[1]['text']);
        // the sub level step points at the step that shows the groups
        self::assertStringContainsString('in the chart of step 4.', $steps[6]['text']);
        self::assertSame([], array_filter(array_column($steps, 'note')));
    }

    public function testAMissingPanelLeavesItsStepWithoutAChart(): void
    {
        $steps = (new HallOverview([], null, StackPartsSection::SHOW_BASE))->steps();

        self::assertSame([], array_filter(array_column($steps, 'chart')));
        self::assertCount(5, array_filter(array_column($steps, 'note'), static fn (?string $n): bool => str_starts_with((string) $n, 'Its chart is missing')));
    }

    public function testAnotherShowBaseIsNamedBesideTheStackChart(): void
    {
        $steps = (new HallOverview(self::sections(), self::stack(), '2026-12-19-krampustek'))->steps();

        self::assertSame('The measured charts stand for 2026-12-18-hall-tuned, not for 2026-12-19-krampustek.', $steps[1]['note']);
    }

    /**
     * @return list<array{id: string, title: string, panels?: list<array{id?: string, title: string, svg: string, read?: string, legend?: list<array{color: string, label: string, kind: string}>, table?: array{head: list<string>, rows: list<list<string>>}}>}>
     */
    private static function sections(): array
    {
        $panel = static fn (string $id, string $name): array => ['id' => $id, 'title' => $name, 'svg' => '<svg>'.$name.'</svg>', 'read' => 'read '.$name, 'legend' => []];

        return [
            ['id' => 'bench', 'title' => 'Bench loopbacks'],
            ['id' => 'stack-parts', 'title' => 'Groups alone and the stack, measured', 'panels' => [$panel(StackPartsSection::GROUPS, 'groups'), $panel(StackPartsSection::WIZARD, 'wizard')]],
            ['id' => 'delays', 'title' => 'Delays', 'panels' => [['title' => 'arrivals', 'svg' => '<svg/>'], $panel(DelaysSection::PAIR_LOSS, 'pair'), $panel(DelaysSection::TOP_LOSS, 'top')]],
        ];
    }

    /**
     * @return array{legend: list<array{color: string, label: string, kind: string}>, magnitude: string, phase: string}
     */
    private static function stack(): array
    {
        return ['legend' => [], 'magnitude' => '<svg>magnitude</svg>', 'phase' => '<svg>phase</svg>'];
    }
}
