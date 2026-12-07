<?php

namespace App\Measurement;

use App\Filter\Chain;
use App\Protocol\Channel;
use App\Protocol\Labels;
use App\Protocol\Scale;

/**
 * Renders what a DSP output would play, in software: one period of an excitation through the output's filters,
 * polarity, delay and gain (Chain::output()). The laptop rig plays it instead of the device, so the settings of
 * the simulated device can be heard on any sound card.
 *
 * Filtering is circular, which is exact for a periodic excitation. The compressor is not emulated.
 */
final class SoftwareOutputs
{
    /**
     * @param list<float>          $period one period of a periodic excitation, a power of two long
     * @param array<string, mixed> $output one entry of state.outputs
     *
     * @return list<float>
     */
    public static function render(array $period, array $output, int $rate = Scale::SAMPLE_RATE): array
    {
        $size = \count($period);
        $gain = (int) ($output['gain'] ?? Scale::GAIN_MUTED);
        if (true === ($output['mute'] ?? false) || Scale::GAIN_MUTED === $gain || 0 === (int) ($output['route'] ?? 0)) {
            return array_fill(0, $size, 0.0);
        }
        $chain = Chain::output($output, $rate);
        $linear = 10 ** (Scale::gainToDb($gain) / 20);
        $fft = new Fft($size);
        [$re, $im] = $fft->transform($period);
        $half = $size >> 1;
        for ($k = 0; $k <= $half; ++$k) {
            [$hr, $hi] = $chain->at($k * $rate / $size);
            [$hr, $hi] = [$hr * $linear, $hi * $linear];
            [$re[$k], $im[$k]] = [$re[$k] * $hr - $im[$k] * $hi, $re[$k] * $hi + $im[$k] * $hr];
            if ($k > 0 && $k < $half) {
                [$re[$size - $k], $im[$size - $k]] = [$re[$k], -$im[$k]];
            }
        }
        // DC and half the rate are their own mirrors and stay real
        $im[0] = 0.0;
        $im[$half] = 0.0;

        return $fft->inverse(array_values($re), array_values($im))[0];
    }

    /**
     * What the software path leaves out for this output.
     *
     * @param array<string, mixed> $output
     *
     * @return list<string>
     */
    public static function warnings(int $channel, array $output): array
    {
        $ratio = (int) ($output['comp']['ratio'] ?? 0);
        if (0 === $ratio) {
            return [];
        }

        return [\sprintf('%s has its compressor at %s, which the laptop rig does not emulate.', Channel::label($channel), Labels::COMP_RATIOS[$ratio] ?? (string) $ratio)];
    }
}
