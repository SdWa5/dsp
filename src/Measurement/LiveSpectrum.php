<?php

namespace App\Measurement;

/**
 * A running spectrum for the live view: per update one Hann-windowed FFT of the newest samples, summed into
 * 1/12-octave bands and averaged exponentially. There is no Welch bookkeeping; a slow update simply sees newer
 * samples.
 */
final class LiveSpectrum
{
    public const SIZE = 8192;

    private readonly Fft $fft;
    /** @var list<float> */
    private readonly array $window;
    /** @var list<float> */
    public readonly array $freqs;
    /** @var list<array{int, int}> first and last bin of every band */
    private readonly array $bins;
    private readonly float $scale;
    /** @var list<float>|null band power */
    private ?array $average = null;

    /**
     * @param float $alpha weight of the newest update, 1 shows it alone
     */
    public function __construct(int $rate = 48000, private readonly float $alpha = 0.3, int $perOctave = 12)
    {
        $this->fft = new Fft(self::SIZE);
        $window = [];
        for ($i = 0; $i < self::SIZE; ++$i) {
            $window[] = 0.5 - 0.5 * cos(2 * M_PI * $i / self::SIZE);
        }
        $this->window = $window;
        // Parseval: a full-scale sine reads 0 dB in its band, whatever the window spreads it over
        $this->scale = 4 / (self::SIZE * array_sum(array_map(static fn (float $w): float => $w * $w, $window)));
        $width = $rate / self::SIZE;
        $half = 2 ** (1 / (2 * $perOctave));
        $bins = [];
        $this->freqs = Response::grid(20.0, 20000.0, $perOctave);
        foreach ($this->freqs as $hz) {
            $from = max(1, (int) ceil($hz / $half / $width));
            $to = min(self::SIZE >> 1, (int) floor($hz * $half / $width));
            $bins[] = $to < $from ? [(int) round($hz / $width), (int) round($hz / $width)] : [$from, $to];
        }
        $this->bins = $bins;
    }

    /**
     * Adds the newest SIZE samples, or all of them padded with silence in front when fewer arrived.
     *
     * @param list<float> $samples
     */
    public function update(array $samples): void
    {
        $newest = \array_slice($samples, -self::SIZE);
        $newest = [...array_fill(0, self::SIZE - \count($newest), 0.0), ...$newest];
        $power = $this->fft->power(array_map(static fn (float $x, float $w): float => $x * $w, $newest, $this->window));
        $bands = array_map(static fn (array $range): float => array_sum(\array_slice($power, $range[0], $range[1] - $range[0] + 1)), $this->bins);
        $this->average = null === $this->average ? $bands : array_map(
            fn (float $old, float $new): float => $this->alpha * $new + (1 - $this->alpha) * $old,
            $this->average, $bands,
        );
    }

    /**
     * The averaged bands in dB, full-scale sine 0 dB, null before the first update.
     *
     * @return list<float>|null
     */
    public function db(): ?array
    {
        return null === $this->average ? null : array_map(fn (float $p): float => round(10 * log10(max($p * $this->scale, 1e-20)), 1), $this->average);
    }
}
