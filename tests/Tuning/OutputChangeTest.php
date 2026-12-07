<?php

namespace App\Tests\Tuning;

use App\Protocol\Scale;
use App\Tuning\OutputChange;
use PHPUnit\Framework\TestCase;

final class OutputChangeTest extends TestCase
{
    /**
     * Out1 and Out2 at 0 dB without filters, band 1 of each a bypassed -6 dB peak at 1 kHz, Q 2.
     *
     * @return array<string, mixed>
     */
    private static function state(): array
    {
        $peq = array_fill(0, 7, ['type' => 0, 'freq' => 100, 'q' => 20, 'gain' => Scale::PEQ_GAIN_UNITY, 'bypass' => true]);
        $peq[0] = ['type' => 0, 'freq' => Scale::hzToIndex(1000.0), 'q' => Scale::qToIndex(2.0), 'gain' => Scale::dbToPeqGain(-6.0), 'bypass' => true];
        $output = [
            'gain' => Scale::GAIN_UNITY, 'delay' => 0, 'phase' => false, 'eq_bypass' => false,
            'hpf' => ['slope' => 0, 'freq' => 0], 'lpf' => ['slope' => 0, 'freq' => 300],
            'peq' => $peq, 'comp' => ['ratio' => 1],
        ];

        return ['outputs' => [$output, $output]];
    }

    /**
     * @param array<string, mixed> $after path => value
     *
     * @return list<array{path: string, before: mixed, after: mixed}>
     */
    private static function changes(array $after): array
    {
        $state = self::state();
        $changes = [];
        foreach ($after as $path => $value) {
            [, $index, $key] = explode('.', $path, 3);
            $before = $state['outputs'][(int) $index];
            foreach (explode('.', $key) as $part) {
                $before = $before[$part];
            }
            $changes[] = ['path' => $path, 'before' => $before, 'after' => $value];
        }

        return $changes;
    }

    public function testADelayTurnsThePhase(): void
    {
        $change = OutputChange::of(self::state(), [8], self::changes(['outputs.0.delay' => 12]));
        [$re, $im] = $change->at(1000.0);
        $angle = -2 * M_PI * 1000 * 12 / 48000;

        self::assertEqualsWithDelta(cos($angle), $re, 1e-9);
        self::assertEqualsWithDelta(sin($angle), $im, 1e-9);
        self::assertEqualsWithDelta(0.0, $change->db(1000.0), 1e-9);
    }

    public function testPolarityAndGain(): void
    {
        [$re, $im] = OutputChange::of(self::state(), [8], self::changes(['outputs.0.phase' => true]))->at(1000.0);
        self::assertEqualsWithDelta(-1.0, $re, 1e-9);
        self::assertEqualsWithDelta(0.0, $im, 1e-9);

        self::assertEqualsWithDelta(-6.0, OutputChange::of(self::state(), [8], self::changes(['outputs.0.gain' => 220]))->db(1000.0), 1e-9);
    }

    public function testAPeqBandSwitchedOn(): void
    {
        $change = OutputChange::of(self::state(), [8], self::changes(['outputs.0.peq.0.bypass' => false]));

        self::assertEqualsWithDelta(-6.0, $change->db(1000.0), 0.05);
        self::assertEqualsWithDelta(0.0, $change->db(50.0), 0.1);
    }

    public function testNoChangeIsExactlyOne(): void
    {
        // A change of Out2 leaves Out1 alone
        self::assertSame([1.0, 0.0], OutputChange::of(self::state(), [8], self::changes(['outputs.1.delay' => 12]))->at(1000.0));
        self::assertSame([1.0, 0.0], OutputChange::of(self::state(), [8, 9], [])->at(1000.0));
    }

    public function testTwoOutputsGiveTheMean(): void
    {
        [$re, $im] = OutputChange::of(self::state(), [8, 9], self::changes(['outputs.0.gain' => 220]))->at(1000.0);

        self::assertEqualsWithDelta((10 ** (-6 / 20) + 1) / 2, $re, 1e-9);
        self::assertEqualsWithDelta(0.0, $im, 1e-9);
    }
}
