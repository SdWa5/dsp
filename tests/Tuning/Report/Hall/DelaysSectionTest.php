<?php

namespace App\Tests\Tuning\Report\Hall;

use App\Tuning\Report\Hall\DelaysSection;
use App\Tuning\Report\Hall\HallDelays;
use App\Tuning\Report\Hall\HallTakes;
use PHPUnit\Framework\TestCase;

/**
 * The Delays section on the committed fixture: the settings table, one panel per chart with its legend and reading,
 * the numbers it reads off the curves, and the note without a delays file.
 */
final class DelaysSectionTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../../../fixtures/hall-2026-12-16';

    public function testDrawsTheTableAndEveryChart(): void
    {
        $section = new DelaysSection(HallDelays::find([self::FIXTURE]));

        $built = $section->build(new HallTakes([self::FIXTURE]));

        self::assertSame('delays', $built['id']);
        self::assertFalse($section->claims('subs-cand-i-r1'));
        self::assertSame(['Output', 'Box', 'Delay', 'Polarity', 'Change', 'Filters (unchanged)'], $built['table']['head'] ?? null);
        $rows = $built['table']['rows'];
        self::assertCount(3, $rows);
        self::assertSame('192 samples (4.00 ms) → 302 samples (6.29 ms)', $rows[0][2]);
        self::assertSame('normal → inverted', $rows[1][3]);
        self::assertSame('0 samples (0.00 ms) → 384 samples (8.00 ms)', $rows[2][2]);

        $panels = $built['panels'] ?? [];
        self::assertCount(8, $panels);
        self::assertStringStartsWith('P1 (M1), 5 m on the stack axis: sub arrivals', $panels[0]['title']);
        foreach ($panels as $panel) {
            self::assertStringStartsWith('<svg', $panel['svg'], $panel['title']);
            self::assertGreaterThan(2, substr_count($panel['svg'], '<path'), $panel['title']);
            self::assertNotEmpty($panel['legend'] ?? [], $panel['title']);
            self::assertNotSame('', $panel['read'] ?? '', $panel['title']);
        }
        // before and after are separate plots of one panel, labelled on their y axis
        self::assertStringContainsString('>before</text>', $panels[0]['svg']);
        self::assertStringContainsString('>after</text>', $panels[0]['svg']);
        // the loss charts mark the settings
        self::assertStringContainsString('>I</text>', $panels[3]['svg']);
        self::assertStringContainsString('>set 8.0 ms</text>', $panels[6]['svg']);

        self::assertStringContainsString('at P1/P3/P2 (M1/M2/M3): 3.57/1.90/2.94 dB before, 0.87/0.54/0.66 dB with I', (string) $built['result']);
        self::assertStringContainsString('1.68 dB at tops 0 ms, 0.48 dB at 8.0 ms', (string) $built['result']);
        self::assertStringContainsString('20 ms gate +8.15 ms, 30 ms gate +7.95 ms, full +1.05 ms', $panels[6]['read'] ?? '');
        self::assertStringContainsString('At 40 Hz I is 11.6/9.5/9.8 dB above now', $panels[4]['read'] ?? '');
        self::assertContains('Sub/top mean: 20 ms best +8.15 ms (0.45 dB), at 0 ms 1.68 dB, at 8.0 ms 0.48 dB; 30 ms best +7.95 ms (0.76 dB), at 0 ms 1.76 dB, at 8.0 ms 0.77 dB; full best +1.05 ms (1.00 dB), at 0 ms 1.37 dB, at 8.0 ms 1.38 dB.', $built['list']);
    }

    public function testWithoutADelaysFileTheSectionSaysSo(): void
    {
        $built = (new DelaysSection(null))->build(new HallTakes([self::FIXTURE]));

        self::assertStringContainsString('No delays-*.json', (string) $built['note']);
        self::assertArrayNotHasKey('panels', $built);
    }

    public function testOnsetIsTheFirstRiseAboveHalfTheMaximum(): void
    {
        // a reflection at 30 ms louder than the direct sound at 10 ms
        $envelope = [[0.0, 0.0], [10.0, 0.6], [20.0, 0.1], [30.0, 1.0]];

        self::assertSame(10.0, DelaysSection::onset($envelope));
        self::assertSame(0.0, DelaysSection::onset([]));
    }

    public function testAtReadsTheNearestBand(): void
    {
        $curve = [[31.25, -2.0, true], [39.37, 3.8, true], [49.61, 4.1, true]];

        self::assertSame(3.8, DelaysSection::at($curve, 40.0));
        self::assertSame(-2.0, DelaysSection::at($curve, 25.0));
    }
}
