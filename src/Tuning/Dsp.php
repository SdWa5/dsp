<?php

namespace App\Tuning;

use App\Protocol\Channel;

/**
 * Output addresses across the DSPs of one tuning session. DSP 1 keeps the channel indices of Channel (Out1 = 8),
 * DSP n adds (n - 1) * STRIDE, so "dsp2:out1" is 24. The state index of an output stays "index - 8" on every DSP,
 * which DspSet's merged state follows.
 */
final class Dsp
{
    public const STRIDE = 16;
    /** Most DSPs in one session */
    public const MAX = 4;

    /**
     * @param int $dsp     1-based DSP number
     * @param int $channel channel index on that DSP (Out1 = 8)
     */
    public static function index(int $dsp, int $channel): int
    {
        if ($dsp < 1 || $dsp > self::MAX) {
            throw new \OutOfRangeException(\sprintf('DSP must be 1..%d, got %d.', self::MAX, $dsp));
        }

        return ($dsp - 1) * self::STRIDE + $channel;
    }

    /**
     * The 1-based DSP number of an index.
     */
    public static function dsp(int $index): int
    {
        return intdiv($index, self::STRIDE) + 1;
    }

    /**
     * The channel index of an index on its own DSP.
     */
    public static function channel(int $index): int
    {
        return $index % self::STRIDE;
    }

    /**
     * "out3" on DSP 1 or "dsp2:out3" (case-insensitive).
     */
    public static function parse(string $name): int
    {
        $name = trim($name);
        if (!preg_match('/^dsp(\d+):(.+)$/i', $name, $m)) {
            return Channel::parse($name);
        }

        return self::index((int) $m[1], Channel::parse($m[2]));
    }

    /**
     * Lower-case name ("out3", "dsp2:out3").
     */
    public static function name(int $index): string
    {
        return strtolower(str_replace(' ', ':', self::label($index)));
    }

    /**
     * Display label ("Out3", "DSP2 Out3").
     */
    public static function label(int $index): string
    {
        $dsp = self::dsp($index);

        return (1 === $dsp ? '' : 'DSP'.$dsp.' ').Channel::label(self::channel($index));
    }

    public static function isOutput(int $index): bool
    {
        return $index >= 0 && self::dsp($index) <= self::MAX && Channel::isOutput(self::channel($index));
    }
}
