<?php

declare(strict_types=1);

namespace App\Tests\Docs;

use App\Docs\SpeakerGraphs;
use App\Stack\StackCharts;
use App\Tuning\Report\Hall\HallHires;
use App\Tuning\Report\Hall\HallParamChecks;
use App\Tuning\Report\Hall\HallTakes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The curves are read back from the drawing, whose plot reaches from 20 Hz at x 42 to the highest frequency at x 492
 * and from +10 dB at y 44 to −30 dB at y 284. The groups of the stack and the one with changes have frames of their own.
 */
final class SpeakerGraphsTest extends TestCase
{
    private const FLEXY = '#f47230';
    private const SKRAM = '#257de0';
    private const TOP = '#00b894';
    private const ACHENBACH = '#e24d8b';

    /** Left edge and lowest frequency, highest dB and pixels per dB */
    private const LEVEL = [42, 20, 10, 6];
    private const GROUPS = [42, 20, 30, 4.8];
    private const CHANGE = [33, 1000, 6, 20];

    /** @var array<string, string> */
    private static array $graphs = [];

    public static function setUpBeforeClass(): void
    {
        $root = \dirname(__DIR__, 2);
        $checks = HallParamChecks::find([$root.'/tests/fixtures/hall-2026-12-16']);
        $stands = HallHires::find([$root.'/tests/fixtures/hall-2026-12-16']);
        $krampustek = HallHires::find([$root.'/tests/fixtures/krampustek-2026-12-19']);
        self::assertNotNull($checks);
        self::assertNotNull($stands);
        self::assertNotNull($krampustek);
        self::$graphs = SpeakerGraphs::draw(
            (string) file_get_contents($root.'/docs/measurements.html'),
            new HallTakes([$root.'/tests/fixtures/hall-2026-12-16']),
            $stands,
            $krampustek,
            $checks,
            StackCharts::load($root.'/files/presets/2026-12-18-hall-tuned.bin', $root.'/files/presets/2026-12-18-hall-tuned.dcx.json'),
        );
    }

    /**
     * @param array<int|string, float>        $levels dB by Hz: of the table with the subs, and of the takes, calculated
     *                                                apart from this code as the mean power of the three microphones
     * @param array{int, int, int, float|int} $frame
     */
    #[DataProvider('curves')]
    public function testACurveHasTheMeasuredLevels(string $graph, string $color, int $toHz, array $levels, array $frame = self::LEVEL): void
    {
        preg_match('/<path d="M ([^"]+)" fill="none" stroke="'.$color.'"/', self::$graphs[$graph], $path);
        self::assertLevels($levels, $path[1], $toHz, $graph, $frame);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: array<int|string, float>, 4?: array{int, int, int, float|int}}>
     */
    public static function curves(): iterable
    {
        yield 'Achenbach 18 at 1 m' => ['achenbach-18-level', self::ACHENBACH, 2500, [20 => -26, 40 => -1, 100 => 2, 2500 => -11]];
        yield 'Flexy at 1 m' => ['flexy-folded-horn-hybrid-level', self::FLEXY, 2500, [20 => -24, 40 => -3, 100 => 1, 1000 => -13]];
        yield 'Flexy in the hall' => ['flexy-folded-horn-hybrid-hall', self::FLEXY, 2500, [50 => -1.1, 100 => 5.0, 316 => -8.6, 2512 => -15.5]];
        yield 'SKRAM at 1 m' => ['skram-level', self::SKRAM, 2500, [20 => -20, 40 => 0, 100 => 1, 2500 => -27]];
        yield 'SKRAM in the hall' => ['skram-hall', self::SKRAM, 2500, [50 => -5.2, 100 => -1.8, 316 => -4.4, 2512 => -27.1]];
        yield '2×12″ in the hall' => ['self-built-top-2x12-hall', self::TOP, 20000, [200 => -0.1, 501 => 4.7, 3162 => -8.6, 10000 => -11.1]];
        yield '2 Flexy in the stack' => ['flexy-folded-horn-hybrid-stack', self::FLEXY, 20000, ['31.62' => -18.9, '50.12' => 5.8, '100' => 9.2, '199.5' => 6.2], self::GROUPS];
        yield '2 SKRAM in the stack' => ['skram-stack', self::SKRAM, 20000, ['31.62' => 2.1, '50.12' => 4.0, '125.9' => 10.8, '316.2' => -12.7], self::GROUPS];
        yield '12 Flexy at Krampustek' => ['flexy-folded-horn-hybrid-krampustek', self::FLEXY, 20000, ['31.62' => -1.3, '50.12' => 22.0, '100' => 18.6, '316.2' => -11.0], self::GROUPS];
        yield '2 SKRAM at Krampustek' => ['skram-krampustek', self::SKRAM, 20000, ['31.62' => 8.3, '50.12' => 6.6, '125.9' => 11.4, '316.2' => -11.3], self::GROUPS];
        yield '2×12″ at Krampustek' => ['self-built-top-2x12-krampustek', self::TOP, 20000, ['199.5' => -1.8, '501.2' => 2.7, '2512' => -10.6, '3548' => -20.8]];
        yield 'one of the factory beside it' => ['self-built-top-2x12-krampustek', '#9d9db0', 20000, ['199.5' => -2.0, '1000' => -2.0, '5012' => 2.3, '10000' => -3.0]];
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
     * The level of our own top in the hall hardly changes with its printed HF horns. Its direct sound does, from 8 to
     * 13 kHz near the axis. The levels are calculated apart from this code.
     */
    public function testTheHornsOfTheTopAreSolidAndTheTopWithoutThemDashed(): void
    {
        [$without, $with] = self::pair('self-built-top-2x12-horns');
        self::assertLevels(['396.9' => 4.4, '1000' => -2.2, '5040' => 4.0, '8980' => -5.9, '16000' => -6.8], $with, 20000, 'with HF horns');
        self::assertLevels(['396.9' => 4.3, '1000' => -2.9, '5040' => 4.4, '8980' => -7.6, '16000' => -5.6], $without, 20000, 'without HF horns');

        [$side, $near] = self::pair('self-built-top-2x12-horns-direct');
        self::assertLevels(['1498' => -0.7, '5040' => -0.8, '9243' => 4.5, '12338' => 3.2, '16000' => -0.6], $near, 20000, 'near the axis', self::CHANGE);
        self::assertLevels(['1498' => -2.3, '5040' => -0.8, '6924' => 2.4, '9243' => 0.7, '16000' => -1.2], $side, 20000, 'to the side', self::CHANGE);
    }

    /**
     * The tops are the zero of both rooms, so the subs of the two compare.
     */
    public function testTheTopsOfTheStackAreDashed(): void
    {
        foreach (['stack' => [-5.7, 5.1], 'krampustek' => [-0.2, 5.2]] as $place => [$low, $high]) {
            self::assertSame(1, preg_match('/<path stroke-dasharray="6 4" d="M ([^"]+)"/', self::$graphs["skram-$place"], $tops));
            self::assertLevels(['199.5' => $low, '5012' => $high], $tops[1], 20000, "tops, $place", self::GROUPS);
        }
    }

    /**
     * The speaker of the page is the only one in colour. The noise of the room draws no line of its own.
     */
    public function testOnlyTheSpeakerOfThePageHasAColour(): void
    {
        $lines = static fn (string $graph, string $color): int => (int) preg_match_all('/<path[^>]* d="M [^>]*stroke="'.$color.'"/', self::$graphs[$graph]);

        foreach ([
            'achenbach-18-level' => [self::ACHENBACH, 1, 2],
            'flexy-folded-horn-hybrid-level' => [self::FLEXY, 1, 2],
            'flexy-folded-horn-hybrid-hall' => [self::FLEXY, 1, 1],
            'flexy-folded-horn-hybrid-stack' => [self::FLEXY, 1, 2],
            'flexy-folded-horn-hybrid-krampustek' => [self::FLEXY, 1, 2],
            'flexy-folded-horn-hybrid-filters' => [self::FLEXY, 1, 3],
            'skram-level' => [self::SKRAM, 1, 2],
            'skram-hall' => [self::SKRAM, 1, 1],
            'skram-stack' => [self::SKRAM, 1, 2],
            'skram-krampustek' => [self::SKRAM, 1, 2],
            'skram-filters' => [self::SKRAM, 1, 3],
            'self-built-top-2x12-hall' => [self::TOP, 1, 2],
            'self-built-top-2x12-krampustek' => [self::TOP, 1, 1],
            'self-built-top-2x12-horns' => [self::TOP, 2, 0],
            'self-built-top-2x12-horns-direct' => [self::TOP, 2, 1],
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
     * The dashed line of our own top in a graph and the solid one above it.
     *
     * @return array{string, string}
     */
    private static function pair(string $graph): array
    {
        preg_match_all('/<path([^>]*) d="M ([^"]+)" fill="none" stroke="'.self::TOP.'"/', self::$graphs[$graph], $lines);
        self::assertSame([' stroke-dasharray="6 4"', ''], $lines[1], $graph);

        return [$lines[2][0], $lines[2][1]];
    }

    /**
     * @param array<int|string, float>        $levels dB by Hz
     * @param array{int, int, int, float|int} $frame
     */
    private static function assertLevels(array $levels, string $path, int $toHz, string $graph, array $frame = self::LEVEL): void
    {
        [$left, $fromHz, $ceiling, $pixels] = $frame;
        $points = array_map(static fn (string $point): array => array_map('floatval', explode(',', $point)), explode(' L ', $path));

        foreach ($levels as $hz => $db) {
            $x = $left + (492 - $left) * log((float) $hz / $fromHz) / log($toHz / $fromHz);
            $nearest = array_reduce($points, static fn (array $best, array $point): array => abs($point[0] - $x) < abs($best[0] - $x) ? $point : $best, $points[0]);
            self::assertEqualsWithDelta($x, $nearest[0], 1, "$graph has a point at $hz Hz");
            self::assertEqualsWithDelta($db, $ceiling - ($nearest[1] - 44) / $pixels, 0.06, "$graph at $hz Hz");
        }
    }
}
