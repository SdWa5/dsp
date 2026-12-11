<?php

namespace App\Measurement;

/**
 * One frame of the realtime analyzer: a windowed FFT of the newest samples of the mic and, when given, of the
 * reference, summed into fractional-octave bands. Per band it returns the mic and reference power and the
 * cross spectrum conj(ref)·mic, so that the browser averages these sums over frames and derives the spectrum
 * (RTA), the transfer function magnitude and phase, and the coherence |Sxy|²/(Sxx·Syy) from the averages.
 *
 * The caller hands in windows that are already aligned: the reference window is read as many frames earlier as
 * the removed delay (a delay line), so both hold the same content and the phase shows what is left after the time
 * of flight. The delay itself comes from DelaySearch.
 *
 * With a reference and $impulse it also returns the frame's impulse response (ca. 46 kB of JSON, so only when a
 * browser shows it), IR_PRE samples before and IR_POST after the
 * removed delay: the inverse FFT of H1 = Sxy/Sxx per bin with the negative frequencies zeroed, whose real part is
 * the impulse response (ir) and whose imaginary part its Hilbert transform (irh), so the browser averages both
 * and draws the ETC from the envelope √(ir² + irh²). Bins without reference energy are damped by a floor of 10⁻⁶
 * of the strongest reference bin.
 */
final class AnalyzerFrame
{
    public const SIZES = [4096, 8192, 16384, 32768, 65536];
    public const WINDOWS = ['hann', 'blackman-harris', 'flattop', 'rect'];
    public const RESOLUTIONS = [3, 6, 12, 24, 48];
    /** Impulse response samples before the removed delay; assets/lib/analyzer.js IR_PRE matches it */
    public const IR_PRE = 64;
    /** Impulse response samples from the removed delay on, 42.7 ms at 48 kHz */
    public const IR_POST = 2048;
    private const IR_FLOOR = 1e-6;

    /** @var array<int, Fft> */
    private static array $ffts = [];

    /**
     * @param list<float>      $mic       at least $size samples, else padded with silence in front
     * @param list<float>|null $reference same length as $mic and aligned with it, null for the spectrum alone
     * @param bool             $impulse   with a reference, also the impulse response ir and irh
     *
     * @return array{freqs: list<float>, mic: list<float>, ref: list<float>|null, re: list<float>|null, im: list<float>|null, ir: list<float>|null, irh: list<float>|null, rms: float}
     */
    public static function compute(array $mic, ?array $reference, int $size = 8192, string $window = 'hann', int $perOctave = 12, int $rate = Recorder::RATE, bool $impulse = false): array
    {
        if (!\in_array($size, self::SIZES, true)) {
            throw new \InvalidArgumentException(\sprintf('The FFT size must be one of %s.', implode(', ', self::SIZES)));
        }
        if (!\in_array($perOctave, self::RESOLUTIONS, true)) {
            throw new \InvalidArgumentException(\sprintf('The band resolution must be one of %s per octave.', implode(', ', self::RESOLUTIONS)));
        }
        $w = self::window($window, $size);
        // Parseval: a full-scale sine reads 0 dB in its band, whatever the window spreads it over
        $scale = 4 / ($size * array_sum(array_map(static fn (float $v): float => $v * $v, $w)));
        $fft = self::$ffts[$size] ??= new Fft($size);
        $mic = self::newest($mic, $size);
        [$xr, $xi] = $fft->transform(array_map(static fn (float $x, float $v): float => $x * $v, $mic, $w));
        $bins = self::bins($size, $rate, $perOctave);
        $half = $size >> 1;
        $micPower = $refPower = $cre = $cim = [];
        for ($k = 0; $k <= $half; ++$k) {
            $micPower[] = $xr[$k] * $xr[$k] + $xi[$k] * $xi[$k];
        }
        $result = [
            'freqs' => array_map(static fn (float $f): float => round($f, 1), Response::grid(20.0, 20000.0, $perOctave)),
            'mic' => self::sum($micPower, $bins, $scale),
            'ref' => null, 're' => null, 'im' => null, 'ir' => null, 'irh' => null,
            'rms' => round(Levels::of($mic)->rms, 1),
        ];
        if (null === $reference) {
            return $result;
        }
        $reference = self::newest($reference, $size);
        [$rr, $ri] = $fft->transform(array_map(static fn (float $x, float $v): float => $x * $v, $reference, $w));
        for ($k = 0; $k <= $half; ++$k) {
            $refPower[] = $rr[$k] * $rr[$k] + $ri[$k] * $ri[$k];
            // Cross spectrum conj(R)·M
            $cre[] = $rr[$k] * $xr[$k] + $ri[$k] * $xi[$k];
            $cim[] = $rr[$k] * $xi[$k] - $ri[$k] * $xr[$k];
        }

        return ($impulse ? self::impulse($fft, $cre, $cim, $refPower) : []) + [
            'ref' => self::sum($refPower, $bins, $scale),
            're' => self::sum($cre, $bins, $scale),
            'im' => self::sum($cim, $bins, $scale),
        ] + $result;
    }

    /**
     * The analytic impulse response of H1 = conj(R)·M / (|R|² + floor), see the class comment.
     *
     * @param list<float> $cre      cross spectrum, bins 0..size/2
     * @param list<float> $cim
     * @param list<float> $refPower
     *
     * @return array{ir: list<float>|null, irh: list<float>|null}
     */
    private static function impulse(Fft $fft, array $cre, array $cim, array $refPower): array
    {
        $floor = self::IR_FLOOR * ([] === $refPower ? 0.0 : max($refPower));
        if ($floor <= 0.0) {
            return ['ir' => null, 'irh' => null];
        }
        $size = $fft->size;
        $half = $size >> 1;
        $hr = $hi = array_fill(0, $size, 0.0);
        for ($k = 0; $k <= $half; ++$k) {
            // Analytic signal: DC and Nyquist once, the positive frequencies twice, the negative ones zero
            $gain = (0 === $k || $half === $k ? 1.0 : 2.0) / ($refPower[$k] + $floor);
            $hr[$k] = $gain * $cre[$k];
            $hi[$k] = $gain * $cim[$k];
        }
        [$re, $im] = $fft->inverse(array_values($hr), array_values($hi));
        $ir = $irh = [];
        for ($n = -self::IR_PRE; $n < self::IR_POST; ++$n) {
            $index = ($n + $size) % $size;
            $ir[] = (float) \sprintf('%.4e', $re[$index]);
            $irh[] = (float) \sprintf('%.4e', $im[$index]);
        }

        return ['ir' => $ir, 'irh' => $irh];
    }

    /**
     * @return list<float>
     */
    public static function window(string $name, int $size): array
    {
        $coefficients = match ($name) {
            'hann' => [0.5, 0.5],
            'blackman-harris' => [0.35875, 0.48829, 0.14128, 0.01168],
            'flattop' => [0.21557895, 0.41663158, 0.277263158, 0.083578947, 0.006947368],
            'rect' => [1.0],
            default => throw new \InvalidArgumentException(\sprintf('The window must be one of %s.', implode(', ', self::WINDOWS))),
        };
        $window = [];
        for ($i = 0; $i < $size; ++$i) {
            $v = 0.0;
            foreach ($coefficients as $j => $a) {
                $v += (0 === $j % 2 ? 1 : -1) * $a * cos(2 * M_PI * $j * $i / $size);
            }
            $window[] = $v;
        }

        return $window;
    }

    /**
     * @param list<float> $samples
     *
     * @return list<float>
     */
    private static function newest(array $samples, int $size): array
    {
        $newest = \array_slice($samples, -$size);

        return [...array_fill(0, $size - \count($newest), 0.0), ...$newest];
    }

    /**
     * First and last bin of every band; a band narrower than a bin takes its nearest bin.
     *
     * @return list<array{int, int}>
     */
    private static function bins(int $size, int $rate, int $perOctave): array
    {
        $width = $rate / $size;
        $half = 2 ** (1 / (2 * $perOctave));
        $bins = [];
        foreach (Response::grid(20.0, 20000.0, $perOctave) as $hz) {
            $from = max(1, (int) ceil($hz / $half / $width));
            $to = min($size >> 1, (int) floor($hz * $half / $width));
            $bins[] = $to < $from ? [(int) round($hz / $width), (int) round($hz / $width)] : [$from, $to];
        }

        return $bins;
    }

    /**
     * Band sums, scaled, rounded to five significant digits so that quiet bands keep theirs.
     *
     * @param list<float>           $values
     * @param list<array{int, int}> $bins
     *
     * @return list<float>
     */
    private static function sum(array $values, array $bins, float $scale): array
    {
        return array_map(static function (array $range) use ($values, $scale): float {
            $sum = 0.0;
            for ($k = $range[0]; $k <= $range[1]; ++$k) {
                $sum += $values[$k];
            }

            return (float) \sprintf('%.4e', $sum * $scale);
        }, $bins);
    }
}
