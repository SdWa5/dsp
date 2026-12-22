<?php

namespace App\Measurement;

/**
 * Whether every mic is on its input, from a recording without a signal during which the mics are tapped one after the
 * other in the order of their inputs.
 */
final class MicCheck
{
    /** A tap peaks far above this, -17 to -22 dBFS in the hall on 2026-12-16 */
    private const TAP = -50.0;
    /** A loopback without a signal stays below this unless it hums */
    private const HUM = -60.0;

    /**
     * @param list<int> $mics      inputs in the order of the taps
     * @param int|null  $reference input of the loopback
     *
     * @return array{ok: bool, inputs: list<array{input: int, role: 'mic'|'reference', peak_db: float, peak_at: float, clipped: int, problem: string|null}>}
     */
    public static function of(string $wav, array $mics, ?int $reference): array
    {
        $inputs = [];
        $before = null;
        foreach ($mics as $mic) {
            [$levels, $at] = self::loudest($wav, $mic);
            $problem = self::broken($levels) ?? match (true) {
                $levels->peak < self::TAP => 'No tap is heard. Check the cable, the input and 48 V.',
                null !== $before && $at <= $before[1] => \sprintf('Its loudest moment is not after the one of IN%d. The mics are swapped, or they were tapped in another order.', $before[0]),
                default => null,
            };
            $inputs[] = self::row($mic, 'mic', $levels, $at, $problem);
            $before = [$mic, $at];
        }
        if (null !== $reference) {
            [$levels, $at] = self::loudest($wav, $reference);
            $problem = self::broken($levels) ?? ($levels->peak > self::HUM ? 'The loopback is not silent. Check it for hum and switch 48 V off on its group.' : null);
            $inputs[] = self::row($reference, 'reference', $levels, $at, $problem);
        }

        return ['ok' => [] === array_filter(array_column($inputs, 'problem')), 'inputs' => $inputs];
    }

    /**
     * What a person reads: "passed", or the inputs with a problem.
     *
     * @param array{ok: bool, inputs: list<array{input: int, problem: string|null, ...}>} $check
     */
    public static function text(array $check): string
    {
        $problems = [];
        foreach ($check['inputs'] as ['input' => $input, 'problem' => $problem]) {
            if (null !== $problem) {
                $problems[] = \sprintf('IN%d: %s', $input, $problem);
            }
        }

        return [] === $problems ? 'passed' : implode(' ', $problems);
    }

    private static function broken(Levels $levels): ?string
    {
        return match (true) {
            $levels->peak <= Levels::FLOOR => 'Digital silence. Check that the right interface records.',
            0 !== $levels->clipped => \sprintf('It clipped %d samples. Lower its gain or press PAD.', $levels->clipped),
            default => null,
        };
    }

    /**
     * @return array{Levels, float} the levels and the second of the peak
     */
    private static function loudest(string $wav, int $input): array
    {
        ['samples' => $samples, 'rate' => $rate] = Measurer::samples($wav, $input);
        $peak = -1.0;
        $at = 0;
        foreach ($samples as $i => $x) {
            if (abs($x) > $peak) {
                $peak = abs($x);
                $at = $i;
            }
        }

        return [Levels::of($samples), Measurer::SKIP + $at / $rate];
    }

    /**
     * @param 'mic'|'reference' $role
     *
     * @return array{input: int, role: 'mic'|'reference', peak_db: float, peak_at: float, clipped: int, problem: string|null}
     */
    private static function row(int $input, string $role, Levels $levels, float $at, ?string $problem): array
    {
        return ['input' => $input, 'role' => $role, 'peak_db' => round($levels->peak, 1), 'peak_at' => round($at, 2), 'clipped' => $levels->clipped, 'problem' => $problem];
    }
}
