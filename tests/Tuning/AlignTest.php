<?php

namespace App\Tests\Tuning;

use App\Filter\Crossover;
use App\Tuning\Align;
use App\Tuning\ComplexResponse;
use App\Tuning\TakeSet;
use PHPUnit\Framework\TestCase;

/**
 * Align on Linkwitz-Riley 24 dB ways crossing at 1 kHz.
 */
final class AlignTest extends TestCase
{
    public function testUndoesADelayAndAnInversion(): void
    {
        $low = ComplexResponseTest::of(new Crossover(10, 1000.0, false));
        $high = ComplexResponseTest::of(new Crossover(10, 1000.0, true))->delayed(12.0)->inverted();

        foreach ([-12.0, 0.0, -20.0] as $hint) {
            $solution = Align::solve($low, $high, $hint);
            self::assertEqualsWithDelta(-12.0, $solution['delay'], 0.2, 'hint '.$hint);
            self::assertTrue($solution['invert']);
            self::assertEqualsWithDelta(1000.0, $solution['fx'], 20.0);
            self::assertGreaterThan(1.0, $solution['lossBefore']);
            self::assertLessThan(0.05, $solution['lossAfter']);
        }
    }

    public function testSolvesMeasuredTransfersOnlyWithBothOnsets(): void
    {
        $dir = __DIR__.'/../fixtures/home-bose/';
        $withOnsets = TakeSet::read($dir.'c1-xo-1.json')->transfers;
        // c1-xo-1 without the onset of Out1, as a shot whose arrival is lost
        $take = json_decode((string) file_get_contents($dir.'c1-xo-1.json'), true, flags: \JSON_THROW_ON_ERROR);
        $take['shots'][0]['transfer']['onset'] = null;
        $lostArrival = TakeSet::fromArray($take)->transfers;

        self::assertNotNull(Align::solveTransfers($withOnsets[0], $withOnsets[1]));
        self::assertNull(Align::solveTransfers($lostArrival[0], $lostArrival[1]));
        self::assertNull(Align::solveTransfers($lostArrival[1], $lostArrival[0]));
    }

    public function testLeavesAlignedWaysAlone(): void
    {
        $low = ComplexResponseTest::of(new Crossover(10, 1000.0, false));
        $high = ComplexResponseTest::of(new Crossover(10, 1000.0, true));
        $solution = Align::solve($low, $high, 15.0);
        self::assertEqualsWithDelta(0.0, $solution['delay'], 0.2);
        self::assertFalse($solution['invert']);
        self::assertLessThan(0.05, $solution['lossBefore']);
    }

    public function testIgnoresACrossingWithoutCoherence(): void
    {
        $low = ComplexResponseTest::of(new Crossover(10, 1000.0, false));
        $high = ComplexResponseTest::of(new Crossover(10, 1000.0, true));
        // Noise at +6 dB above 15 kHz crosses the high way there higher than at 1 kHz, but nothing above 12 kHz is coherent
        $noisy = new ComplexResponse(
            $low->freqs,
            array_map(static fn (float $hz, float $v): float => $hz > 15000.0 ? 2.0 : $v, $low->freqs, $low->re),
            array_map(static fn (float $hz, float $v): float => $hz > 15000.0 ? 0.0 : $v, $low->freqs, $low->im),
            array_map(static fn (float $hz, float $v): float => $hz > 12000.0 ? 0.05 : $v, $low->freqs, $low->coherence),
        );

        self::assertEqualsWithDelta(1000.0, Align::crossing($noisy, $high), 20.0);
        self::assertEqualsWithDelta(1000.0, Align::solve($noisy, $high, 0.0)['fx'], 20.0);
    }

    public function testFindsZeroWhenTheHintIsOnePeriodOff(): void
    {
        $low = ComplexResponseTest::of(new Crossover(10, 1000.0, false));
        $high = ComplexResponseTest::of(new Crossover(10, 1000.0, true));
        $solution = Align::solve($low, $high, 50.0);
        self::assertEqualsWithDelta(0.0, $solution['delay'], 0.2);
        self::assertFalse($solution['invert']);
    }

    public function testFindsTheDelayWhenTheHintIsMoreThanOnePeriodOff(): void
    {
        // The onset hint of session B run 2 lay ca. 25 samples, more than one period of the crossing, above the answer
        $low = ComplexResponseTest::of(new Crossover(10, 1000.0, false));
        $high = ComplexResponseTest::of(new Crossover(10, 1000.0, true))->delayed(12.0)->inverted();
        $solution = Align::solve($low, $high, 45.0);
        self::assertEqualsWithDelta(-12.0, $solution['delay'], 0.2);
        self::assertTrue($solution['invert']);
    }

    public function testNeverProposesWorseThanNoChange(): void
    {
        $low = ComplexResponseTest::of(new Crossover(10, 1000.0, false));
        $high = ComplexResponseTest::of(new Crossover(10, 1000.0, true));
        foreach ([40.0, 50.0, 60.0, 80.0, -70.0] as $hint) {
            $solution = Align::solve($low, $high, $hint);
            self::assertLessThanOrEqual($solution['lossBefore'] + 1e-9, $solution['lossAfter'], 'hint '.$hint);
        }
    }

    public function testRefusesWaysThatDoNotCross(): void
    {
        $this->expectException(\RuntimeException::class);
        $flat = ComplexResponseTest::of(new Crossover(0, 1000.0, false));
        Align::solve($flat, $flat->scaled(-10.0), 0.0);
    }
}
