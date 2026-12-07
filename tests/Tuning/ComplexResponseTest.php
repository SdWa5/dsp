<?php

namespace App\Tests\Tuning;

use App\Filter\Biquad;
use App\Filter\Crossover;
use App\Measurement\Polarity;
use App\Measurement\Transfer;
use App\Tuning\ComplexResponse;
use PHPUnit\Framework\TestCase;

final class ComplexResponseTest extends TestCase
{
    /**
     * A flat transfer of $db with a pure delay of $aligned samples, as TransferFunction reports it.
     */
    public static function transfer(float $aligned, float $db = 0.0): Transfer
    {
        $freqs = array_map(static fn (int $k): float => $k * 48000 / 16384, range(0, 8192));

        return new Transfer(48000, (int) round($aligned), $aligned, $aligned, Polarity::Normal, 0.0, 60.0, 16, $freqs, array_fill(0, 8193, $db), array_fill(0, 8193, 0.0), array_fill(0, 8193, 1.0), []);
    }

    /**
     * Linear bins from 2.93 Hz with coherence 1, through $filter.
     */
    public static function of(Crossover $filter): ComplexResponse
    {
        $flat = ComplexResponse::fromTransfer(self::transfer(0.0));

        return $flat->times($filter);
    }

    public function testPutsTheAlignedDelayBack(): void
    {
        $r = ComplexResponse::fromTransfer(self::transfer(12.0, -6.0));
        $k = (int) array_search(1000.0, array_map(static fn (float $f): float => round($f), $r->freqs), true);
        $hz = $r->freqs[$k];
        self::assertEqualsWithDelta(-6.0, $r->db()[$k], 1e-9);
        $expected = rad2deg(atan2(sin(-2 * M_PI * $hz * 12 / 48000), cos(-2 * M_PI * $hz * 12 / 48000)));
        self::assertEqualsWithDelta($expected, $r->degrees()[$k], 1e-6);
        self::assertEqualsWithDelta(0.0, $r->delayed(-12.0)->degrees()[$k], 1e-6);
    }

    public function testAlgebra(): void
    {
        $r = ComplexResponse::fromTransfer(self::transfer(0.0));
        self::assertEqualsWithDelta(6.02, $r->plus($r)->db()[100], 0.01);
        self::assertLessThan(-200 + 1, $r->plus($r->inverted())->db()[100]);
        self::assertEqualsWithDelta(-3.0, $r->scaled(-3.0)->db()[100], 1e-9);
        $smoothed = $r->scaled(-3.0)->smoothed(1 / 6);
        self::assertEqualsWithDelta(-3.0, $smoothed->at(1000.0), 1e-6);
        self::assertGreaterThan(200, \count($smoothed->freqs));
    }

    public function testOverTakesAFilterOutAgain(): void
    {
        $r = self::of(new Crossover(10, 1000.0, false));
        $peak = Biquad::peq(0, 1000.0, -6.0, 2.0);
        $back = $r->times($peak)->over($peak);

        $error = 0.0;
        foreach ($r->freqs as $k => $hz) {
            $error = max($error, abs($back->re[$k] - $r->re[$k]), abs($back->im[$k] - $r->im[$k]));
        }
        self::assertLessThan(1e-9, $error);
        self::assertSame($r->coherence, $back->coherence);
    }

    public function testLinkwitzRileyWaysSumFlat(): void
    {
        $low = self::of(new Crossover(10, 1000.0, false));
        $high = self::of(new Crossover(10, 1000.0, true));
        $sum = $low->plus($high)->smoothed(1 / 6);
        foreach ([200.0, 1000.0, 5000.0] as $hz) {
            self::assertEqualsWithDelta(0.0, $sum->at($hz), 0.05, $hz.' Hz');
        }
    }
}
