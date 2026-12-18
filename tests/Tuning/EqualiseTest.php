<?php

namespace App\Tests\Tuning;

use App\AutoEq\FittedBand;
use App\AutoEq\TargetCurve;
use App\Filter\Chain;
use App\Measurement\Response;
use App\Protocol\Scale;
use App\Tuning\Equalise;
use PHPUnit\Framework\TestCase;

final class EqualiseTest extends TestCase
{
    /**
     * Out1 and Out2 with every PEQ band bypassed at unity.
     *
     * @return array<string, mixed>
     */
    private static function state(): array
    {
        $output = [
            'eq_bypass' => false,
            'peq' => array_fill(0, 7, ['type' => 0, 'freq' => 100, 'q' => 20, 'gain' => Scale::PEQ_GAIN_UNITY, 'bypass' => true]),
        ];

        return ['outputs' => [$output, $output]];
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return list<string>
     */
    private static function warnings(array $state): array
    {
        $grid = Response::grid();
        $flat = new Response($grid, array_fill(0, \count($grid), 0.0));

        return Equalise::propose($flat, $state, [8, 9], [0, 1, 2], TargetCurve::parse('flat'), 200.0, 5000.0)['warnings'];
    }

    public function testAlikeOutputsGiveNoWarning(): void
    {
        self::assertSame([], self::warnings(self::state()));
    }

    public function testWarnsWhenTheGroupBandsDiffer(): void
    {
        $state = self::state();
        $state['outputs'][1]['peq'][1]['gain'] = Scale::dbToPeqGain(-3.0);
        $state['outputs'][1]['peq'][1]['bypass'] = false;

        self::assertSame(['The group EQ bands of Out2 differ from Out1, so the fit starts from those of Out1.'], self::warnings($state));
    }

    public function testABandOutsideTheRangeDoesNotCount(): void
    {
        $state = self::state();
        $state['outputs'][1]['peq'][5]['bypass'] = false;
        $state['outputs'][1]['peq'][5]['gain'] = Scale::dbToPeqGain(6.0);

        self::assertSame([], self::warnings($state));
    }

    /**
     * The 8x8 outputs of the hall on 18.12.2026: Out3 SKRAM HPF 19.7 Hz (index 0), Out4 Flexy HPF 35.1 Hz (index
     * 25), both LPF 185.1 Hz (index 97) LK-24, Out5 and Out6 tops without filters.
     *
     * @return array<string, mixed>
     */
    private static function hall(): array
    {
        $plain = ['hpf' => ['freq' => 0, 'slope' => 0], 'lpf' => ['freq' => 300, 'slope' => 0]];
        $outputs = array_fill(0, 8, $plain);
        $outputs[2] = ['hpf' => ['freq' => 0, 'slope' => 10], 'lpf' => ['freq' => 97, 'slope' => 10]];
        $outputs[3] = ['hpf' => ['freq' => 25, 'slope' => 10], 'lpf' => ['freq' => 97, 'slope' => 10]];

        return ['outputs' => $outputs];
    }

    public function testPassbandHighPassOnly(): void
    {
        $state = self::hall();
        $state['outputs'][2]['lpf']['slope'] = 0;

        self::assertSame([Scale::indexToHz(0), null], Equalise::passband($state, [10]));
    }

    public function testPassbandLowPassOnly(): void
    {
        $state = self::hall();
        $state['outputs'][2]['hpf']['slope'] = 0;

        self::assertSame([null, Scale::indexToHz(97)], Equalise::passband($state, [10]));
    }

    public function testPassbandBothFilters(): void
    {
        [$low, $high] = Equalise::passband(self::hall(), [11]);

        self::assertEqualsWithDelta(35.1, $low, 0.05);
        self::assertEqualsWithDelta(185.1, $high, 0.05);
    }

    public function testPassbandOfSeveralOutputsTakesTheNarrowest(): void
    {
        $state = self::hall();
        $state['outputs'][2]['lpf']['freq'] = 90;

        self::assertSame([Scale::indexToHz(25), Scale::indexToHz(90)], Equalise::passband($state, [10, 11]));
    }

    public function testPassbandWithoutFiltersIsOpen(): void
    {
        self::assertSame([null, null], Equalise::passband(self::hall(), [12, 13]));
        self::assertSame([28.0, 355.0], Equalise::clip([28.0, 355.0], [null, null], 'tops'));
    }

    public function testClipRefusesLessThanAnOctave(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('skram is coherent from 120 to 355 Hz, which leaves less than an octave between its own pass filters (HPF 19.7Hz, LPF 185.1Hz).');

        Equalise::clip([120.0, 355.0], Equalise::passband(self::hall(), [10]), 'skram');
    }

    public function testNoBandAboveTheLowPass(): void
    {
        // SKRAM as measured: LK-24 at 185 Hz and a 6 dB hump at 100 Hz, coherent from 28 to 355 Hz
        $state = self::hall();
        $lpf = Chain::output(['lpf' => $state['outputs'][2]['lpf']]);
        $grid = Response::grid();
        $measured = new Response($grid, array_map(
            static fn (float $f): float => $lpf->db($f) + 6.0 * exp(-(log($f / 100.0, 2) / 0.4) ** 2),
            $grid,
        ));
        $state['outputs'][2] += [
            'eq_bypass' => false,
            'peq' => array_fill(0, 7, ['type' => 0, 'freq' => 100, 'q' => 20, 'gain' => Scale::PEQ_GAIN_UNITY, 'bypass' => true]),
        ];
        [$low, $high] = Equalise::clip([28.0, 355.0], Equalise::passband($state, [10]), 'skram');

        $bands = Equalise::propose($measured, $state, [10], [0, 1, 2, 3], TargetCurve::parse('flat'), $low, $high)['bands'];
        $above = static fn (FittedBand $b): bool => $b->freq > 97;

        self::assertNotSame([], $bands);
        self::assertSame([], array_filter($bands, $above), 'No band above the low pass.');
        $cut = array_filter($bands, static fn (FittedBand $b): bool => $b->gain < Scale::PEQ_GAIN_UNITY && abs(log(Scale::indexToHz($b->freq) / 100.0, 2)) < 0.25);
        self::assertNotSame([], $cut, 'A cut sits on the hump.');

        // The unclipped range of 1.72.0 boosted into the slope
        $old = Equalise::propose($measured, $state, [10], [0, 1, 2, 3], TargetCurve::parse('flat'), 28.0, 355.0)['bands'];
        self::assertNotSame([], array_filter($old, $above));
    }
}
