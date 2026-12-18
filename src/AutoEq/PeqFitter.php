<?php

namespace App\AutoEq;

use App\Measurement\Response;
use App\Protocol\Scale;

/**
 * Fits peaking PEQ bands so that the measured response plus the EQ comes close to the target.
 *
 * Greedy: every new band goes to the largest remaining deviation. A dip only counts as far as it survives
 * 1-octave smoothing, so narrow dips (room nulls) are never filled, while peaks are cut as measured. After each
 * new band all bands are refined by coordinate descent in raw device steps (1/30 octave, 0.1 dB, one Q
 * step), so nothing is lost by rounding when the bands are written.
 *
 * When every band is placed, each band in turn is taken out, the rest refined and a new band placed on the largest
 * remaining deviation; the exchange stays when it lowers the deviation. Then a band whose removal raises the RMS
 * deviation by less than DROP_DB goes. Frequency and Q, and gain and Q, also move together, so a cut can narrow
 * and deepen in one step.
 *
 * Only the shape counts: the measurement is shifted to the target's mean level over the range first.
 */
final class PeqFitter
{
    private const MAX_PASSES = 20;
    private const MOVES = [1, 3];
    private const BOOST_PENALTY = 100.0;
    /** Exchange rounds per band */
    private const EXCHANGE_ROUNDS = 3;
    /** The least cost an exchange must save, in squared dB summed over the points */
    private const EXCHANGE_GAIN = 1e-6;
    /** A band goes when its removal raises the RMS deviation by less than this, in dB */
    private const DROP_DB = 0.05;

    /** @var array<string, list<float>> curve per "freq:gain:q" */
    private array $cache = [];
    /** @var list<float> */
    private array $freqs = [];
    /** @var list<float> */
    private array $deviation = [];
    /** @var list<float> the deviation with every dip capped to its 1-octave smoothed depth */
    private array $fillable = [];
    private FitSettings $settings;

    public function fit(Response $measured, TargetCurve $target, FitSettings $settings): FitResult
    {
        $this->settings = $settings;
        $this->cache = [];
        $freqs = array_values(array_filter($measured->freqs, static fn (float $f): bool => $f >= $settings->low && $f <= $settings->high));
        if (\count($freqs) < 3) {
            throw new \InvalidArgumentException('The measurement has too few points inside the correction range.');
        }
        $this->freqs = $freqs;
        $inRange = $measured->resample($freqs);
        $goal = $target->on($freqs);
        $offset = $goal->mean($settings->low, $settings->high) - $inRange->mean($settings->low, $settings->high);
        $before = $goal->minus($inRange->shift($offset));
        $this->deviation = $before->db;
        $broad = $before->smooth(1.0);
        $this->fillable = array_map(static fn (float $d, float $b): float => $d <= 0 ? $d : min($d, max(0.0, $b)), $before->db, $broad->db);

        /** @var list<FittedBand> $bands */
        $bands = [];
        /** @var list<list<float>> $curves */
        $curves = [];
        while (\count($bands) < $settings->bands && null !== $band = $this->nextBand($curves)) {
            $bands[] = $band;
            $curves[] = $this->curve($band);
            [$bands, $curves] = $this->refine($bands, $curves);
        }
        [$bands, $curves] = $this->exchange($bands, $curves);
        [$bands, $curves] = $this->prune($bands, $curves);

        return new FitResult($bands, $before, new Response($freqs, $this->remaining($curves)));
    }

    /**
     * @param list<list<float>> $curves
     */
    private function nextBand(array $curves): ?FittedBand
    {
        $eq = $this->sum($curves);
        $remaining = array_map(static fn (float $f, float $e): float => $f - $e, $this->fillable, $eq);
        $best = null;
        foreach ($remaining as $i => $r) {
            $allowed = $r < 0 || $eq[$i] < $this->settings->maxBoostDb;
            if ($allowed && abs($r) > $this->settings->toleranceDb && abs($r) > abs($best['value'] ?? 0.0)) {
                $best = ['index' => $i, 'value' => $r];
            }
        }
        if (null === $best) {
            return null;
        }
        [$index, $value] = [$best['index'], $best['value']];
        $sign = $value <=> 0;
        $series = new Response($this->freqs, $remaining);
        // Width: where the deviation has fallen to half on both sides
        [$left, $right] = [$index, $index];
        while ($left > 0 && $series->db[$left - 1] * $sign > 0 && abs($series->db[$left - 1]) >= abs($value) / 2) {
            --$left;
        }
        while ($right < \count($this->freqs) - 1 && $series->db[$right + 1] * $sign > 0 && abs($series->db[$right + 1]) >= abs($value) / 2) {
            ++$right;
        }
        $octaves = max(1 / 15, log($this->freqs[$right] / $this->freqs[$left], 2));
        $q = sqrt(2 ** $octaves) / (2 ** $octaves - 1);
        $gain = max(-$this->settings->maxCutDb, min($this->settings->maxBoostDb, $value));
        $band = new FittedBand(Scale::hzToIndex($this->freqs[$index]), Scale::dbToPeqGain(round($gain, 1)), Scale::qToIndex($q));

        return $this->clamp($band);
    }

    /**
     * @param list<FittedBand>  $bands
     * @param list<list<float>> $curves
     *
     * @return array{list<FittedBand>, list<list<float>>}
     */
    private function refine(array $bands, array $curves): array
    {
        $cost = $this->cost($this->sum($curves));
        for ($pass = 0; $pass < self::MAX_PASSES; ++$pass) {
            $improved = false;
            foreach ($bands as $j => $band) {
                $others = $this->sum(array_values(array_diff_key($curves, [$j => true])));
                foreach ($this->neighbours($band) as $candidate) {
                    $curve = $this->curve($candidate);
                    $candidateCost = $this->cost(array_map(static fn (float $a, float $b): float => $a + $b, $others, $curve));
                    if ($candidateCost < $cost - 1e-9) {
                        [$cost, $band, $bands[$j], $curves[$j], $improved] = [$candidateCost, $candidate, $candidate, $curve, true];
                    }
                }
            }
            if (!$improved) {
                break;
            }
        }

        return [$bands, $curves];
    }

    /**
     * Takes each band out in turn, refines the rest and places a new band on the largest remaining deviation. An
     * exchange that lowers the cost by EXCHANGE_GAIN stays, and the search starts over, at most EXCHANGE_ROUNDS
     * times per band.
     *
     * @param list<FittedBand>  $bands
     * @param list<list<float>> $curves
     *
     * @return array{list<FittedBand>, list<list<float>>}
     */
    private function exchange(array $bands, array $curves): array
    {
        $cost = $this->cost($this->sum($curves));
        for ($round = 0; $round < self::EXCHANGE_ROUNDS * max(1, \count($bands)); ++$round) {
            $improved = false;
            foreach (array_keys($bands) as $j) {
                [$rest, $restCurves] = $this->refine(array_values(array_diff_key($bands, [$j => true])), array_values(array_diff_key($curves, [$j => true])));
                $new = $this->nextBand($restCurves);
                if (null === $new) {
                    continue;
                }
                [$tryBands, $tryCurves] = $this->refine([...$rest, $new], [...$restCurves, $this->curve($new)]);
                $tryCost = $this->cost($this->sum($tryCurves));
                if ($tryCost < $cost - self::EXCHANGE_GAIN) {
                    [$bands, $curves, $cost, $improved] = [$tryBands, $tryCurves, $tryCost, true];
                    break;
                }
            }
            if (!$improved) {
                break;
            }
        }

        return [$bands, $curves];
    }

    /**
     * Drops one band at a time, with the rest refined, while that raises the RMS deviation by less than DROP_DB.
     *
     * @param list<FittedBand>  $bands
     * @param list<list<float>> $curves
     *
     * @return array{list<FittedBand>, list<list<float>>}
     */
    private function prune(array $bands, array $curves): array
    {
        $count = \count($this->freqs);
        do {
            $dropped = false;
            $rms = sqrt($this->cost($this->sum($curves)) / $count);
            foreach (array_keys($bands) as $j) {
                [$rest, $restCurves] = $this->refine(array_values(array_diff_key($bands, [$j => true])), array_values(array_diff_key($curves, [$j => true])));
                if (sqrt($this->cost($this->sum($restCurves)) / $count) - $rms < self::DROP_DB) {
                    [$bands, $curves, $dropped] = [$rest, $restCurves, true];
                    break;
                }
            }
        } while ($dropped && [] !== $bands);

        return [$bands, $curves];
    }

    /**
     * @return list<FittedBand>
     */
    private function neighbours(FittedBand $band): array
    {
        $candidates = [];
        foreach (self::MOVES as $step) {
            foreach ([-$step, $step] as $d) {
                $candidates[] = $band->with(freq: $band->freq + $d);
                $candidates[] = $band->with(gain: $band->gain + $d);
                $candidates[] = $band->with(q: $band->q + $d);
                foreach ([-$step, $step] as $e) {
                    $candidates[] = $band->with(freq: $band->freq + $d, q: $band->q + $e);
                    $candidates[] = $band->with(gain: $band->gain + $d, q: $band->q + $e);
                }
            }
        }

        return array_values(array_filter($candidates, fn (FittedBand $c): bool => $c == $this->clamp($c)));
    }

    private function clamp(FittedBand $band): FittedBand
    {
        $s = $this->settings;
        $gain = max(Scale::dbToPeqGain(-$s->maxCutDb), min(Scale::dbToPeqGain($s->maxBoostDb), $band->gain));
        $maxQ = self::qIndexAtMost($gain > Scale::PEQ_GAIN_UNITY ? $s->maxBoostQ : $s->maxQ);

        return new FittedBand(
            max(self::freqIndexAtLeast($s->low), min(self::freqIndexAtMost($s->high), $band->freq)),
            $gain,
            max(Scale::qToIndex(0.5), min($maxQ, $band->q)),
        );
    }

    /**
     * The lowest frequency index at or above $hz, so a band centre never leaves the range by rounding.
     */
    private static function freqIndexAtLeast(float $hz): int
    {
        $index = Scale::hzToIndex($hz);

        return Scale::indexToHz($index) < $hz - 1e-6 ? $index + 1 : $index;
    }

    /**
     * The highest frequency index at or below $hz, so a band centre never leaves the range by rounding.
     */
    private static function freqIndexAtMost(float $hz): int
    {
        $index = Scale::hzToIndex($hz);

        return Scale::indexToHz($index) > $hz + 1e-6 ? $index - 1 : $index;
    }

    /**
     * The largest Q index whose Q does not exceed $q (qToIndex rounds to the nearest step, which may lie above).
     */
    private static function qIndexAtMost(float $q): int
    {
        $index = Scale::qToIndex($q);

        return Scale::indexToQ($index) > $q + 1e-9 ? $index - 1 : $index;
    }

    /**
     * @param list<float> $eq
     */
    private function cost(array $eq): float
    {
        $cost = 0.0;
        foreach ($this->fillable as $i => $d) {
            $cost += ($d - $eq[$i]) ** 2;
            if ($eq[$i] > $this->settings->maxBoostDb) {
                $cost += self::BOOST_PENALTY * ($eq[$i] - $this->settings->maxBoostDb) ** 2;
            }
        }

        return $cost;
    }

    /**
     * The band's response in dB on the fit's points, cached per band setting for one fit.
     *
     * @return list<float>
     */
    private function curve(FittedBand $band): array
    {
        $key = $band->freq.':'.$band->gain.':'.$band->q;
        if (!isset($this->cache[$key])) {
            if (Scale::PEQ_GAIN_UNITY === $band->gain) {
                $this->cache[$key] = array_fill(0, \count($this->freqs), 0.0);
            } else {
                $biquad = $band->biquad();
                $this->cache[$key] = array_map($biquad->db(...), $this->freqs);
            }
        }

        return $this->cache[$key];
    }

    /**
     * @param list<list<float>> $curves
     *
     * @return list<float>
     */
    private function sum(array $curves): array
    {
        $sum = array_fill(0, \count($this->freqs), 0.0);
        foreach ($curves as $curve) {
            foreach ($curve as $i => $v) {
                $sum[$i] += $v;
            }
        }

        return array_values($sum);
    }

    /**
     * @param list<list<float>> $curves
     *
     * @return list<float>
     */
    private function remaining(array $curves): array
    {
        return array_map(static fn (float $d, float $eq): float => $d - $eq, $this->deviation, $this->sum($curves));
    }
}
