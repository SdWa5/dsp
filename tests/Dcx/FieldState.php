<?php

namespace App\Tests\Dcx;

use App\Dcx\DcxState;

/**
 * Source-derived fixtures: the final state of the field session 2026-11-27 and 28 as docs/measurements.md describes
 * it, built on a blank dump, and the slot for the session's own dump files.
 */
final class FieldState
{
    /** Where Sepp's part0.syx and part1.syx go once they arrive (files/ is Git-ignored) */
    public const SYX_DIRECTORY = __DIR__.'/../../files/dcx2496';

    /**
     * Tops on OUT1..4: OUT1/3 woofer 100 Hz HPF and 2510 Hz LPF, OUT2/4 horn 2510 Hz HPF, all Butterworth 24 dB;
     * OUT2 EQ 2 at 12 kHz -2 dB Q 1, OUT4 EQ 1 at 3850 Hz -3 dB Q 1; 6.5 ms on OUT1..4; sources A/A/B/B/A/A; all six
     * outputs muted. Which delay parameter held the 6.5 ms is not recorded; here it is the short delay, 2232 mm.
     */
    public static function state(): DcxState
    {
        $values = [];
        foreach ([1, 2, 3, 4, 5, 6] as $out) {
            $values["out$out.mute"] = true;
            $values["out$out.source"] = \in_array($out, [3, 4], true) ? 'B' : 'A';
        }
        foreach ([1, 3] as $out) {
            $values += ["out$out.highpass_filter" => 'but24', "out$out.highpass_frequency" => 100, "out$out.lowpass_filter" => 'but24', "out$out.lowpass_frequency" => 2510];
        }
        foreach ([2, 4] as $out) {
            $values += ["out$out.highpass_filter" => 'but24', "out$out.highpass_frequency" => 2510, "out$out.lowpass_filter" => 'off'];
        }
        foreach ([1, 2, 3, 4] as $out) {
            $values += ["out$out.delay_on" => true, "out$out.short_delay" => 2232, "out$out.eq_on" => true];
        }
        $values += ['out2.eq_number' => 2, 'out2.eq2.frequency' => 12000, 'out2.eq2.gain' => -2, 'out2.eq2.q' => 1.0, 'out2.eq2.type' => 'Bandpass'];
        $values += ['out4.eq_number' => 1, 'out4.eq1.frequency' => 3850, 'out4.eq1.gain' => -3, 'out4.eq1.q' => 1.0, 'out4.eq1.type' => 'Bandpass'];

        return self::build($values);
    }

    /**
     * A blank state with the given values set by path.
     *
     * @param array<string, bool|int|float|string> $values
     */
    public static function build(array $values, ?DcxState $base = null): DcxState
    {
        $state = $base ?? self::neutral();
        foreach ($values as $path => $value) {
            [$channel, $param] = DcxState::address($path);
            $state = $state->with($channel, $param, DcxState::toRaw($channel, $param, $value));
        }

        return $state;
    }

    /**
     * A blank dump with every gain at 0 dB, which raw 0 is not.
     */
    public static function neutral(): DcxState
    {
        $state = DcxState::blank();
        foreach (range(1, 10) as $channel) {
            $state = $state->with($channel, 2, DcxState::toRaw($channel, 2, 0.0));
            foreach (range(1, DcxState::EQS) as $eq) {
                $state = $state->with($channel, 21 + 5 * ($eq - 1), DcxState::toRaw($channel, 21, 0.0));
            }
        }

        return $state;
    }
}
