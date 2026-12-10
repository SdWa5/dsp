<?php

namespace App\Measurement;

/**
 * Finds how many frames the mic lags the reference, independent of the analyzer's display FFT size.
 *
 * A linear cross correlation of the newest SPAN mic frames against the newest SPAN + RANGE reference frames,
 * through one FFT of length L = SPAN + RANGE with the mic zero-padded: c = IFFT(conj(FFT(m)) · FFT(r)) gives
 * c[j] = Σ m[t]·r[t + j] without wrap-around for j in 0..RANGE. The peak j gives the delay RANGE − j, its sign the
 * polarity. The range is 0 to 16384 frames, 341 ms or 117 m at 48 kHz and 343 m/s; a mic earlier than its
 * reference is physically impossible with a loopback or the played file and is not searched.
 */
final class DelaySearch
{
    public const SPAN = 16384;
    public const RANGE = 16384;
    /** The worker searches on every EVERY-th frame. */
    public const EVERY = 4;

    private static ?Fft $fft = null;

    /**
     * @param list<float> $mic       SPAN samples, the newest mic frames
     * @param list<float> $reference SPAN + RANGE samples ending at the same frame
     *
     * @return array{delay: int, polarity: int}|null null for wrong lengths or silence
     */
    public static function find(array $mic, array $reference): ?array
    {
        if (self::SPAN !== \count($mic) || self::SPAN + self::RANGE !== \count($reference)) {
            return null;
        }
        $fft = self::$fft ??= new Fft(self::SPAN + self::RANGE);
        [$mr, $mi] = $fft->transform([...$mic, ...array_fill(0, self::RANGE, 0.0)]);
        [$rr, $ri] = $fft->transform($reference);
        $cr = $ci = [];
        foreach ($mr as $k => $re) {
            // conj(M)·R
            $cr[] = $re * $rr[$k] + $mi[$k] * $ri[$k];
            $ci[] = $re * $ri[$k] - $mi[$k] * $rr[$k];
        }
        [$c] = $fft->inverse($cr, $ci);
        $peak = 0;
        for ($j = 1; $j <= self::RANGE; ++$j) {
            if (abs($c[$j]) > abs($c[$peak])) {
                $peak = $j;
            }
        }
        if (abs($c[$peak]) < 1e-9) {
            return null;
        }

        return ['delay' => self::RANGE - $peak, 'polarity' => $c[$peak] < 0 ? -1 : 1];
    }
}
