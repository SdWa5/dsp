<?php

declare(strict_types=1);

namespace App\Docs;

/**
 * The passive third-order Butterworth crossover between the MF and the HF drivers of our own top, and what another
 * frequency or an L-pad on one of the ways would make of a take with the earlier board.
 *
 * The takes heard both ways together. So $louder says how much louder HF is than MF at the same voltage, which nobody
 * measured, and the same difference holds at every frequency. The ways add up as powers, as those of an odd-order
 * Butterworth crossover do when both arrive at the same time.
 *
 * A pad above zero attenuates HF by that many decibels, one below zero MF. Levels are decibels by their frequency in
 * hertz.
 *
 * @phpstan-type Levels array<int, float>
 * @phpstan-type Board array{split: float, pad: float, deviation: float, gain: float}
 */
final class PassiveSplit
{
    /** The design of the board. */
    public const DESIGN_HZ = 6500;
    /** What the L-pad of the earlier board took from HF. */
    public const FORMER_PAD = 5;

    private const SPLITS = [3000, 12000, 250];
    private const PADS = [-10, 10, 0.5];

    /**
     * What a board changes against the earlier one, in decibels.
     */
    public static function change(float $hz, float $louder, float $split = self::DESIGN_HZ, float $pad = 0): float
    {
        return 10 * log10(self::power($hz, $louder, $split, $pad) / self::power($hz, $louder, self::DESIGN_HZ, self::FORMER_PAD));
    }

    /**
     * How unevenly a board follows the target, as the standard deviation in decibels, and the gain it needs for that.
     *
     * @param Levels $measured
     * @param Levels $target
     *
     * @return Board
     */
    public static function rate(array $measured, array $target, float $louder, float $split = self::DESIGN_HZ, float $pad = 0): array
    {
        $apart = [];
        foreach (array_intersect_key($measured, $target) as $hz => $db) {
            $apart[] = $db + self::change($hz, $louder, $split, $pad) - $target[$hz];
        }
        if ([] === $apart) {
            throw new \InvalidArgumentException('The take and its target share no frequency.');
        }
        $mean = array_sum($apart) / \count($apart);
        $squares = array_map(static fn (float $db): float => ($db - $mean) ** 2, $apart);

        return ['split' => $split, 'pad' => $pad, 'deviation' => sqrt(array_sum($squares) / \count($squares)), 'gain' => -$mean];
    }

    /**
     * The board that follows the target most evenly.
     *
     * @param Levels $measured
     * @param Levels $target
     *
     * @return Board
     */
    public static function best(array $measured, array $target, float $louder): array
    {
        $best = self::rate($measured, $target, $louder);
        foreach (range(...self::SPLITS) as $split) {
            foreach (range(...self::PADS) as $pad) {
                $board = self::rate($measured, $target, $louder, $split, $pad);
                if ($board['deviation'] < $best['deviation']) {
                    $best = $board;
                }
            }
        }

        return $best;
    }

    private static function power(float $hz, float $louder, float $split, float $pad): float
    {
        $mid = 1 / (1 + ($hz / $split) ** 6);

        return $mid * 10 ** (min($pad, 0) / 10) + (1 - $mid) * 10 ** (($louder - max($pad, 0)) / 10);
    }
}
