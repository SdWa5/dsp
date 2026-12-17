<?php

namespace App\Measurement;

use App\Protocol\Frame;

/**
 * The gain steps that fade the played outputs of a solo in after the test tone starts and out before it stops, so
 * the speakers get no abrupt onset. In the hall on 2026-12-17 the SKRAM showed onset peaks 1 to 3.4 dB above the
 * steady tone without a fade and none with 0.5 s (tools/hall/pop-capture.php). The reference output is never
 * faded, since its loopback is the measured signal.
 *
 * Playback writes $floor together with the setup, before the tone, then each $up step, then records, then each
 * $down step before the tone stops. $back belongs to the restore: it puts the faded outputs back to their gains
 * before the solo, also when the run fails between the floor and the end of the fade.
 */
final readonly class Fade
{
    public const SECONDS = 0.5;
    public const FLOOR_DB = -60.0;
    public const STEP_SECONDS = 0.05;

    /**
     * @param list<Frame>       $floor the faded outputs at FLOOR_DB
     * @param list<list<Frame>> $up    one write per step, up to the gains of the recording
     * @param list<list<Frame>> $down  one write per step, back down to FLOOR_DB
     * @param list<Frame>       $back  the faded outputs at their gains before the solo
     * @param float             $step  seconds per step
     */
    public function __construct(
        public array $floor,
        public array $up,
        public array $down,
        public array $back,
        public float $step,
    ) {
    }
}
