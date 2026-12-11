<?php

namespace App\Measurement;

use App\Protocol\Scale;

/**
 * How long the room takes to decay into its noise floor after the excitation stops.
 *
 * The silence after a shot is cut into frames of FRAME samples. The floor is the quietest frame, and the decay
 * ends at the first frame within MARGIN_DB of it. A decay that reaches the end of the silence is at least that
 * long, so the caller compares it with FRACTION of the window it handed over.
 */
final class Decay
{
    public const FRAME = 480;
    public const MARGIN_DB = 3.0;
    /** Share of the window from which a decay counts as reaching it */
    public const FRACTION = 0.9;
    /** A decay smaller than this above the floor is lost in the noise and reads as none */
    private const MIN_RANGE_DB = 10.0;
    private const MIN_FRAMES = 10;

    /**
     * Seconds from the first sample of $silence until the level reaches the floor, or null when no decay shows.
     *
     * @param list<float> $silence the recording from the end of the excitation on
     */
    public static function seconds(array $silence, int $rate = Scale::SAMPLE_RATE): ?float
    {
        $levels = [];
        foreach (array_chunk($silence, self::FRAME) as $frame) {
            if (self::FRAME !== \count($frame)) {
                break;
            }
            $power = array_sum(array_map(static fn (float $x): float => $x * $x, $frame)) / self::FRAME;
            $levels[] = 10 * log10(max($power, 1e-20));
        }
        if (\count($levels) < self::MIN_FRAMES) {
            return null;
        }
        $floor = min($levels);
        if ($levels[0] - $floor < self::MIN_RANGE_DB) {
            return null;
        }
        foreach ($levels as $k => $level) {
            if ($level <= $floor + self::MARGIN_DB) {
                return $k * self::FRAME / $rate;
            }
        }

        return null;
    }
}
