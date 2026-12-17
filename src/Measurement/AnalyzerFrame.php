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
 * of flight. The delay itself comes from DelaySearch. computeMany() takes several mics that share one reference
 * window and transforms that reference once.
 */
final class AnalyzerFrame
{
    public const SIZES = [4096, 8192, 16384, 32768, 65536];
    public const WINDOWS = ['hann', 'blackman-harris', 'flattop', 'rect'];
    public const RESOLUTIONS = [3, 6, 12, 24, 48];

    /** @var array<int, Fft> */
    private static array $ffts = [];

    /** @var array<string, list<float>> windows by name and size */
    private static array $windows = [];

    /** @var array<string, list<array{int, int}>> band bins by size, rate and resolution */
    private static array $bins = [];

    /**
     * @param list<float>      $mic       at least $size samples, else padded with silence in front
     * @param list<float>|null $reference same length as $mic and aligned with it, null for the spectrum alone
     *
     * @return array{freqs: list<float>, mic: list<float>, ref: list<float>|null, re: list<float>|null, im: list<float>|null, rms: float}
     */
    public static function compute(array $mic, ?array $reference, int $size = 8192, string $window = 'hann', int $perOctave = 12, int $rate = Recorder::RATE): array
    {
        $many = self::computeMany([$mic], $reference, $size, $window, $perOctave, $rate);
        $one = $many['mics'][0];

        return ['freqs' => $many['freqs'], 'mic' => $one['mic'], 'ref' => $many['ref'], 're' => $one['re'], 'im' => $one['im'], 'rms' => $one['rms']];
    }

    /**
     * Several mics against one reference window: the reference is transformed once, each mic once.
     *
     * @param non-empty-array<int, list<float>> $mics      samples by input, each as in compute()
     * @param list<float>|null                  $reference aligned with every mic, null for the spectra alone
     *
     * @return array{freqs: list<float>, ref: list<float>|null, mics: non-empty-array<int, array{mic: list<float>, re: list<float>|null, im: list<float>|null, rms: float}>}
     */
    public static function computeMany(array $mics, ?array $reference, int $size = 8192, string $window = 'hann', int $perOctave = 12, int $rate = Recorder::RATE): array
    {
        if (!\in_array($size, self::SIZES, true)) {
            throw new \InvalidArgumentException(\sprintf('The FFT size must be one of %s.', implode(', ', self::SIZES)));
        }
        if (!\in_array($perOctave, self::RESOLUTIONS, true)) {
            throw new \InvalidArgumentException(\sprintf('The band resolution must be one of %s per octave.', implode(', ', self::RESOLUTIONS)));
        }
        $w = self::$windows[$window.'|'.$size] ??= self::window($window, $size);
        // Parseval: a full-scale sine reads 0 dB in its band, whatever the window spreads it over
        $scale = 4 / ($size * array_sum(array_map(static fn (float $v): float => $v * $v, $w)));
        $fft = self::$ffts[$size] ??= new Fft($size);
        $bins = self::$bins[$size.'|'.$rate.'|'.$perOctave] ??= self::bins($size, $rate, $perOctave);
        $half = $size >> 1;
        $rr = $ri = null;
        $result = [
            'freqs' => array_map(static fn (float $f): float => round($f, 1), Response::grid(20.0, 20000.0, $perOctave)),
            'ref' => null,
            'mics' => [],
        ];
        if (null !== $reference) {
            [$rr, $ri] = $fft->transform(array_map(static fn (float $x, float $v): float => $x * $v, self::newest($reference, $size), $w));
            $refPower = [];
            for ($k = 0; $k <= $half; ++$k) {
                $refPower[] = $rr[$k] * $rr[$k] + $ri[$k] * $ri[$k];
            }
            $result['ref'] = self::sum($refPower, $bins, $scale);
        }
        foreach ($mics as $input => $samples) {
            $samples = self::newest($samples, $size);
            [$xr, $xi] = $fft->transform(array_map(static fn (float $x, float $v): float => $x * $v, $samples, $w));
            $micPower = $cre = $cim = [];
            for ($k = 0; $k <= $half; ++$k) {
                $micPower[] = $xr[$k] * $xr[$k] + $xi[$k] * $xi[$k];
            }
            if (null !== $rr) {
                for ($k = 0; $k <= $half; ++$k) {
                    // Cross spectrum conj(R)·M
                    $cre[] = $rr[$k] * $xr[$k] + $ri[$k] * $xi[$k];
                    $cim[] = $rr[$k] * $xi[$k] - $ri[$k] * $xr[$k];
                }
            }
            $result['mics'][$input] = [
                'mic' => self::sum($micPower, $bins, $scale),
                're' => null === $rr ? null : self::sum($cre, $bins, $scale),
                'im' => null === $rr ? null : self::sum($cim, $bins, $scale),
                'rms' => round(Levels::of($samples)->rms, 1),
            ];
        }

        return $result;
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
