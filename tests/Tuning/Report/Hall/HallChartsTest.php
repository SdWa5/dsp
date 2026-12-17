<?php

namespace App\Tests\Tuning\Report\Hall;

use App\Tuning\Report\Hall\HallCharts;
use App\Tuning\SessionCharts;
use PHPUnit\Framework\TestCase;

final class HallChartsTest extends TestCase
{
    public function testDifferenceIsCoherentOnlyWhereBothAre(): void
    {
        $a = [['hz' => 100.0, 'db' => -10.0, 'coherence' => 0.9], ['hz' => 125.9, 'db' => -8.0, 'coherence' => 0.9], ['hz' => 158.5, 'db' => -6.0, 'coherence' => 0.2]];
        $b = [['hz' => 100.0, 'db' => -12.0, 'coherence' => 0.4], ['hz' => 125.9, 'db' => -9.0, 'coherence' => 0.8]];

        self::assertSame([[100.0, 2.0, false], [125.9, 1.0, true]], HallCharts::difference($a, $b));
    }

    public function testBandsWithoutCoherenceCountAsCoherent(): void
    {
        $levels = [['hz' => 20.0, 'db' => -70.0], ['hz' => 25.1, 'db' => -72.0]];

        self::assertSame([[20.0, -70.0, true], [25.1, -72.0, true]], HallCharts::transferCurve($levels));
        self::assertSame([[20.0, 0.0, true], [25.1, 0.0, true]], HallCharts::difference($levels, $levels));
    }

    public function testMeanAndSpanReadTheCoherentBandsOnly(): void
    {
        $curve = [[100.0, 9.0, false], [125.9, 1.0, true], [158.5, 3.0, true], [199.5, -20.0, false]];

        self::assertSame(2.0, HallCharts::coherentMean($curve));
        self::assertSame([125.9, 158.5], HallCharts::coherentSpan($curve));
        self::assertNull(HallCharts::coherentMean([[100.0, 1.0, false]]));
        self::assertNull(HallCharts::coherentSpan([]));
    }

    public function testLinesFadeIncoherentRunsAndShareTheirEdges(): void
    {
        $curve = [[100.0, 1.0, false], [125.9, 2.0, true], [158.5, 3.0, true], [199.5, 4.0, false]];

        $lines = HallCharts::lines($curve, '#257de0');

        self::assertCount(3, $lines);
        self::assertSame(['#257de0'.SessionCharts::FADED, '#257de0', '#257de0'.SessionCharts::FADED], array_map(static fn ($l): string => $l->color, $lines));
        self::assertSame([SessionCharts::THIN, SessionCharts::THICK, SessionCharts::THIN], array_map(static fn ($l): int => $l->size, $lines));
        // the coherent run starts at the last faded point, and the faded tail at the last coherent one
        self::assertSame([log10(100.0), 1.0], $lines[1]->points[0]);
        self::assertSame([log10(158.5), 3.0], $lines[2]->points[0]);
    }

    public function testCoherentOnlyDropsTheRestWithoutBridgingIt(): void
    {
        $curve = [[100.0, 1.0, true], [125.9, 30.0, false], [158.5, 3.0, true], [199.5, 4.0, true]];

        $lines = HallCharts::lines($curve, '#257de0', coherentOnly: true);

        self::assertCount(2, $lines);
        // a lone coherent band becomes a short tick
        self::assertCount(2, $lines[0]->points);
        self::assertSame([[log10(158.5), 3.0], [log10(199.5), 4.0]], $lines[1]->points);
    }

    public function testNumbersReadWithoutANegativeZero(): void
    {
        self::assertSame('0.0', HallCharts::db(-0.04));
        self::assertSame('−0.1', HallCharts::db(-0.06));
        self::assertSame('+2', HallCharts::db(2.0, 0));
        self::assertSame('–', HallCharts::db(null));
        self::assertSame('F1 +0.2 dB, F2 nothing coherent', HallCharts::perMic(['F1' => 0.2, 'F2' => null]));
        self::assertSame('160 Hz', HallCharts::hz(158.5));
        self::assertSame('2.5 kHz', HallCharts::hz(2511.9));
        self::assertSame('16 kHz', HallCharts::hz(15848.9));
        self::assertSame('31.5 Hz', HallCharts::hz(31.6));
        self::assertSame('1.25 kHz', HallCharts::hz(1258.9));
    }

    public function testColoursRunInFixedOrder(): void
    {
        self::assertSame('#257de0', HallCharts::color(0));
        self::assertSame('#6a4ce2', HallCharts::color(6));
        self::assertSame('#257de0', HallCharts::color(7));
    }
}
