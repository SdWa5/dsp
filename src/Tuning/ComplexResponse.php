<?php

namespace App\Tuning;

use App\Filter\Section;
use App\Measurement\Levels;
use App\Measurement\Response;
use App\Measurement\Transfer;

/**
 * A measured complex response H(f) with its coherence, on the time base of its take: the delay that Transfer
 * leaves out of the phase is put back, so the responses of one take add up as the shots would in the room.
 */
final readonly class ComplexResponse
{
    /**
     * @param list<float> $freqs     ascending, above 0 Hz
     * @param list<float> $re
     * @param list<float> $im
     * @param list<float> $coherence 0..1
     */
    public function __construct(
        public array $freqs,
        public array $re,
        public array $im,
        public array $coherence,
        public int $rate = 48000,
    ) {
    }

    /**
     * |H| and phase of the transfer with its aligned delay put back, from 1 Hz up. Works on the bins of a
     * fresh Transfer and on the thinned points of one read back from a take's JSON.
     */
    public static function fromTransfer(Transfer $t): self
    {
        $freqs = $re = $im = $coherence = [];
        foreach ($t->freqs as $k => $hz) {
            if ($hz < 1.0) {
                continue;
            }
            $magnitude = 10 ** ($t->magnitude[$k] / 20);
            $phase = deg2rad($t->phase[$k]) - 2 * M_PI * $hz * $t->aligned / $t->rate;
            $freqs[] = $hz;
            $re[] = $magnitude * cos($phase);
            $im[] = $magnitude * sin($phase);
            $coherence[] = $t->coherence[$k];
        }

        return new self($freqs, $re, $im, $coherence, $t->rate);
    }

    /**
     * Sum with a response on the same frequencies, the coherence the lower of both.
     */
    public function plus(self $other): self
    {
        $this->sameGrid($other);

        return new self(
            $this->freqs,
            array_map(static fn (float $a, float $b): float => $a + $b, $this->re, $other->re),
            array_map(static fn (float $a, float $b): float => $a + $b, $this->im, $other->im),
            array_map(static fn (float $a, float $b): float => min($a, $b), $this->coherence, $other->coherence),
            $this->rate,
        );
    }

    /**
     * This response through a filter, e.g. an allpass a proposal adds.
     */
    public function times(Section $filter): self
    {
        $re = $im = [];
        foreach ($this->freqs as $k => $hz) {
            [$hr, $hi] = $filter->at($hz);
            $re[] = $this->re[$k] * $hr - $this->im[$k] * $hi;
            $im[] = $this->re[$k] * $hi + $this->im[$k] * $hr;
        }

        return new self($this->freqs, $re, $im, $this->coherence, $this->rate);
    }

    /**
     * This response with a filter taken out, e.g. the band a proposal replaces.
     */
    public function over(Section $filter): self
    {
        $re = $im = [];
        foreach ($this->freqs as $k => $hz) {
            [$cr, $ci] = $filter->at($hz);
            $norm = max($cr * $cr + $ci * $ci, 1e-24);
            $re[] = ($this->re[$k] * $cr + $this->im[$k] * $ci) / $norm;
            $im[] = ($this->im[$k] * $cr - $this->re[$k] * $ci) / $norm;
        }

        return new self($this->freqs, $re, $im, $this->coherence, $this->rate);
    }

    /**
     * Delayed by $samples, which may be fractional or negative.
     */
    public function delayed(float $samples): self
    {
        $re = $im = [];
        foreach ($this->freqs as $k => $hz) {
            $angle = -2 * M_PI * $hz * $samples / $this->rate;
            [$c, $s] = [cos($angle), sin($angle)];
            $re[] = $this->re[$k] * $c - $this->im[$k] * $s;
            $im[] = $this->re[$k] * $s + $this->im[$k] * $c;
        }

        return new self($this->freqs, $re, $im, $this->coherence, $this->rate);
    }

    public function inverted(): self
    {
        return $this->scaledBy(-1.0);
    }

    public function scaled(float $db): self
    {
        return $this->scaledBy(10 ** ($db / 20));
    }

    /**
     * @return list<float>
     */
    public function db(): array
    {
        return array_map(static fn (float $re, float $im): float => Levels::db(sqrt($re * $re + $im * $im)), $this->re, $this->im);
    }

    /**
     * @return list<float>
     */
    public function degrees(): array
    {
        return array_map(static fn (float $re, float $im): float => rad2deg(atan2($im, $re)), $this->re, $this->im);
    }

    /**
     * |H| on Response::grid() as the power mean over $octaves around every grid point.
     */
    public function smoothed(float $octaves, int $perOctave = 24): Response
    {
        $half = 2 ** ($octaves / 2);
        $power = array_map(static fn (float $re, float $im): float => $re * $re + $im * $im, $this->re, $this->im);
        $count = \count($this->freqs);
        $freqs = $db = [];
        [$from, $to, $sum] = [0, 0, 0.0];
        foreach (Response::grid(20.0, min(20000.0, $this->freqs[$count - 1]), $perOctave) as $f) {
            // A sliding window over the ascending bins
            while ($to < $count && $this->freqs[$to] <= $f * $half) {
                $sum += $power[$to++];
            }
            while ($from < $to && $this->freqs[$from] < $f / $half) {
                $sum -= $power[$from++];
            }
            if ($to > $from) {
                $freqs[] = $f;
                $db[] = Levels::db(sqrt(max(0.0, $sum) / ($to - $from)));
            }
        }

        return new Response($freqs, $db);
    }

    private function scaledBy(float $factor): self
    {
        return new self(
            $this->freqs,
            array_map(static fn (float $v): float => $v * $factor, $this->re),
            array_map(static fn (float $v): float => $v * $factor, $this->im),
            $this->coherence,
            $this->rate,
        );
    }

    private function sameGrid(self $other): void
    {
        if (\count($this->freqs) !== \count($other->freqs) || $this->rate !== $other->rate) {
            throw new \InvalidArgumentException('Only responses on the same frequencies add up.');
        }
    }
}
