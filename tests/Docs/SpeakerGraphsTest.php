<?php

declare(strict_types=1);

namespace App\Tests\Docs;

use App\Docs\SpeakerGraphs;
use App\Stack\StackCharts;
use App\Tuning\Report\Hall\HallParamChecks;
use App\Tuning\Report\Hall\HallTakes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The curves are read back from the drawing, whose plot reaches from 20 Hz at x 42 to the highest frequency at x 492
 * and from +10 dB at y 44 to −30 dB at y 284.
 */
final class SpeakerGraphsTest extends TestCase
{
    private const FLEXY = '#f47230';
    private const SKRAM = '#257de0';
    private const TOP = '#00b894';
    private const ACHENBACH = '#e24d8b';

    /** @var array<string, string> */
    private static array $graphs = [];

    public static function setUpBeforeClass(): void
    {
        $root = \dirname(__DIR__, 2);
        $checks = HallParamChecks::find([$root.'/tests/fixtures/hall-2026-12-16']);
        self::assertNotNull($checks);
        self::$graphs = SpeakerGraphs::draw(
            (string) file_get_contents($root.'/docs/measurements.html'),
            new HallTakes([$root.'/tests/fixtures/hall-2026-12-16']),
            $checks,
            StackCharts::load($root.'/files/presets/2026-12-18-hall-tuned.bin', $root.'/files/presets/2026-12-18-hall-tuned.dcx.json'),
        );
    }

    /**
     * @param array<int, float> $levels dB by Hz: of the table with the subs, and of the takes, calculated apart from
     *                                  this code as the mean power of the three microphones
     */
    #[DataProvider('curves')]
    public function testACurveHasTheMeasuredLevels(string $graph, string $color, int $toHz, array $levels): void
    {
        preg_match('/<path d="M ([^"]+)" fill="none" stroke="'.$color.'"/', self::$graphs[$graph], $path);
        self::assertLevels($levels, $path[1], $toHz, $graph);
    }

    /**
     * @return iterable<string, array{string, string, int, array<int, float>}>
     */
    public static function curves(): iterable
    {
        yield 'Achenbach 18 at 1 m' => ['achenbach-18-level', self::ACHENBACH, 2500, [20 => -26, 40 => -1, 100 => 2, 2500 => -11]];
        yield 'Flexy at 1 m' => ['flexy-folded-horn-hybrid-level', self::FLEXY, 2500, [20 => -24, 40 => -3, 100 => 1, 1000 => -13]];
        yield 'Flexy in the hall' => ['flexy-folded-horn-hybrid-hall', self::FLEXY, 2500, [50 => -1.1, 100 => 5.0, 316 => -8.6, 2512 => -15.5]];
        yield 'SKRAM at 1 m' => ['skram-level', self::SKRAM, 2500, [20 => -20, 40 => 0, 100 => 1, 2500 => -27]];
        yield 'SKRAM in the hall' => ['skram-hall', self::SKRAM, 2500, [50 => -5.2, 100 => -1.8, 316 => -4.4, 2512 => -27.1]];
        yield '2×12″ in the hall' => ['self-built-top-2x12-hall', self::TOP, 20000, [200 => -0.1, 501 => 4.7, 3162 => -8.6, 10000 => -11.1]];
    }

    /**
     * Two of four vents closed: louder below 25 Hz, quieter above. The levels are calculated apart from this code.
     */
    public function testTheVentsOfTheSkramAreSolidOpenAndDashedClosed(): void
    {
        $graph = self::$graphs['skram-vents'];
        preg_match_all('/<path([^>]*) d="M ([^"]+)" fill="none" stroke="'.self::SKRAM.'"/', $graph, $lines);

        self::assertSame([' stroke-dasharray="6 4"', ''], $lines[1]);
        self::assertLevels(['20' => -16.5, '25.2' => -14.8, '31.75' => -10.8, '63.5' => 1.6, '160' => -4.1], $lines[2][0], 200, 'two vents closed');
        self::assertLevels(['20' => -24.1, '25.2' => -10.5, '31.75' => -5.9, '63.5' => 1.5, '160' => -7.9], $lines[2][1], 200, 'four vents open');
        self::assertStringContainsString('>200 Hz</text>', $graph);
    }

    /**
     * The speaker of the page is the only one in colour.
     */
    public function testOnlyTheSpeakerOfThePageHasAColour(): void
    {
        $lines = static fn (string $graph, string $color): int => (int) preg_match_all('/<path[^>]* d="M [^>]*stroke="'.$color.'"/', self::$graphs[$graph]);

        foreach ([
            'achenbach-18-level' => [self::ACHENBACH, 1, 2],
            'flexy-folded-horn-hybrid-level' => [self::FLEXY, 1, 2],
            'flexy-folded-horn-hybrid-hall' => [self::FLEXY, 1, 1],
            'flexy-folded-horn-hybrid-filters' => [self::FLEXY, 1, 3],
            'skram-level' => [self::SKRAM, 1, 2],
            'skram-hall' => [self::SKRAM, 1, 1],
            'skram-filters' => [self::SKRAM, 1, 3],
            'self-built-top-2x12-hall' => [self::TOP, 1, 2],
            'self-built-top-2x12-filters' => [self::TOP, 2, 2],
        ] as $graph => [$color, $own, $others]) {
            self::assertSame($own, $lines($graph, $color), "$graph: lines of the speaker");
            self::assertSame($others, $lines($graph, '#9d9db0'), "$graph: grey lines");
        }
    }

    public function testTheTwinForALightGroundDiffersOnlyInItsColours(): void
    {
        $light = ['#08080c' => '#f5f5f8', '#e8e8f0' => '#101018', '#9d9db0' => '#77778a'];
        foreach (array_filter(array_keys(self::$graphs), static fn (string $name): bool => !str_ends_with($name, '-light')) as $name) {
            self::assertSame(self::$graphs[$name.'-light'], strtr(self::$graphs[$name], $light), $name);
        }
    }

    /**
     * @param array<int|string, float> $levels dB by Hz
     */
    private static function assertLevels(array $levels, string $path, int $toHz, string $graph): void
    {
        $points = array_map(static fn (string $point): array => array_map('floatval', explode(',', $point)), explode(' L ', $path));

        foreach ($levels as $hz => $db) {
            $x = 42 + 450 * log((float) $hz / 20) / log($toHz / 20);
            $nearest = array_reduce($points, static fn (array $best, array $point): array => abs($point[0] - $x) < abs($best[0] - $x) ? $point : $best, $points[0]);
            self::assertEqualsWithDelta($x, $nearest[0], 1, "$graph has a point at $hz Hz");
            self::assertEqualsWithDelta($db, 10 - ($nearest[1] - 44) / 6, 0.06, "$graph at $hz Hz");
        }
    }
}
