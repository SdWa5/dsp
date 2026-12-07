<?php

namespace App\Tests\Support;

use App\Bridge\BridgeClient;
use App\Bridge\HistoryPatch;
use App\Tuning\Settle;

/**
 * Puts Out1 and Out2 of the simulated device into the base state of the home tests: 0 dB, unmuted, routed, no
 * filters, no delay, normal polarity, compressor at 1:1.0.
 */
final class TuningBase
{
    public static function apply(BridgeClient $bridge): void
    {
        $state = $bridge->request('state');
        \assert(\is_array($state));
        $after = [];
        foreach ([0, 1] as $i) {
            $after += [
                "outputs.$i.gain" => 280,
                "outputs.$i.mute" => false,
                "outputs.$i.phase" => false,
                "outputs.$i.delay" => 0,
                "outputs.$i.eq_bypass" => true,
                "outputs.$i.hpf.slope" => 0,
                "outputs.$i.lpf.slope" => 0,
                "outputs.$i.comp.ratio" => 0,
            ];
            if (0 === $state['outputs'][$i]['route']) {
                $after["outputs.$i.route"] = 1;
            }
        }
        $changes = HistoryPatch::changes($state, $after);
        if ([] !== $changes) {
            $bridge->request('history', ['changes' => $changes]);
            Settle::wait($bridge);
        }
    }
}
