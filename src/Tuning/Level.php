<?php

namespace App\Tuning;

use App\Measurement\Response;
use App\Measurement\Solo;
use App\Protocol\Scale;

/**
 * Tuning step 4: the output gain of group B so that its passband level meets group A's plus an offset.
 *
 * An output at compressor ratio 1:1.0 also goes to 1:1.1 from +20 dB, because at 1:1.0 the 8x8 applies a gain
 * off 0 dB more strongly than set (docs/measurements.md). Attack, release and knee stay.
 */
final class Level
{
    /** The quietest gain that still plays, raw 1; raw 0 reads -60 dB but mutes (Scale::GAIN_MUTED) */
    private const LOWEST_DB = -59.5;
    private const HIGHEST_DB = 12.0;

    /**
     * The ranges in Hz the two groups are compared over, from their coherent ranges clipped to their passbands (see
     * Equalise::clip()): both over the overlap when it spans at least an octave, as for two sub groups, else each
     * over its own, as for subs against tops, where the offset is a tonal choice.
     *
     * @param array{float, float} $a
     * @param array{float, float} $b
     *
     * @return array{array{float, float}, array{float, float}}
     */
    public static function ranges(array $a, array $b): array
    {
        $overlap = [max($a[0], $b[0]), min($a[1], $b[1])];

        return $overlap[1] >= 2 * $overlap[0] ? [$overlap, $overlap] : [$a, $b];
    }

    /**
     * @param array{float, float}  $rangeA  passband of A in Hz
     * @param array{float, float}  $rangeB  passband of B in Hz
     * @param array<string, mixed> $state
     * @param non-empty-list<int>  $outputs the outputs of B
     *
     * @return array{change: float, after: array<string, mixed>, warnings: list<string>}
     */
    public static function propose(Response $a, Response $b, array $rangeA, array $rangeB, float $offsetDb, array $state, array $outputs): array
    {
        $change = $a->mean(...$rangeA) + $offsetDb - $b->mean(...$rangeB);
        $after = [];
        $warnings = [];
        foreach ($outputs as $channel) {
            $output = $state['outputs'][$channel - 8];
            $db = Scale::gainToDb((int) $output['gain']) + $change;
            if ($db > self::HIGHEST_DB || $db < self::LOWEST_DB) {
                $warnings[] = \sprintf('Output %d would need %+.1f dB and stops at the end of the gain range.', $channel - 7, $db);
                $db = max(self::LOWEST_DB, min(self::HIGHEST_DB, $db));
            }
            $after['outputs.'.($channel - 8).'.gain'] = Scale::dbToGain($db);
            if (0 === (int) ($output['comp']['ratio'] ?? 0)) {
                $after['outputs.'.($channel - 8).'.comp.ratio'] = Solo::EXACT_RATIO;
                $after['outputs.'.($channel - 8).'.comp.threshold'] = Solo::EXACT_THRESHOLD;
            }
        }

        return ['change' => $change, 'after' => $after, 'warnings' => $warnings];
    }

    /**
     * The warnings for outputs at compressor ratio 1:1.0 with a gain off 0 dB, which a measurement without trim
     * hears exaggerated while the proposal moves them to 1:1.1, see Solo::exaggeratedGain().
     *
     * @param array<string, mixed> $state
     * @param list<int>            $outputs output channel indices
     *
     * @return list<string>
     */
    public static function exaggerated(array $state, array $outputs): array
    {
        $warnings = [];
        foreach ($outputs as $channel) {
            $warning = Solo::exaggeratedGain($channel, $state['outputs'][$channel - 8]);
            if (null !== $warning) {
                $warnings[] = $warning;
            }
        }

        return $warnings;
    }
}
