<?php

namespace App\Tests\Tuning;

use App\AutoEq\TargetCurve;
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
}
