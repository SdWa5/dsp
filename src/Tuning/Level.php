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
            if ($db > 12.0 || $db < -60.0) {
                $warnings[] = \sprintf('Output %d would need %+.1f dB and stops at the end of the gain range.', $channel - 7, $db);
                $db = max(-60.0, min(12.0, $db));
            }
            $after['outputs.'.($channel - 8).'.gain'] = Scale::dbToGain($db);
            if (0 === (int) ($output['comp']['ratio'] ?? 0)) {
                $after['outputs.'.($channel - 8).'.comp.ratio'] = Solo::EXACT_RATIO;
                $after['outputs.'.($channel - 8).'.comp.threshold'] = Solo::EXACT_THRESHOLD;
            }
        }

        return ['change' => $change, 'after' => $after, 'warnings' => $warnings];
    }
}
