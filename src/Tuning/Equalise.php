<?php

namespace App\Tuning;

use App\AutoEq\AutoEq;
use App\AutoEq\FitSettings;
use App\AutoEq\FittedBand;
use App\AutoEq\PeqFitter;
use App\AutoEq\TargetCurve;
use App\Filter\Chain;
use App\Measurement\Response;
use App\Measurement\Transfer;
use App\Protocol\Channel;
use App\Protocol\Scale;

/**
 * Tuning steps 3 and 7: peaking bands on a range of PEQ bands of some outputs, fitted to a target.
 *
 * The measurement includes what those bands do now, so their current response is taken out first, the fit runs
 * on that base, and the prediction is the base plus the new bands. Bands of the range that hold a pass or an
 * allpass filter (types 3 to 6) on any of the outputs are left alone on all of them and named in a warning. The
 * base is that of the first output, and outputs whose bands differ from it get a warning.
 */
final class Equalise
{
    /**
     * @param array<string, mixed> $state
     * @param non-empty-list<int>  $outputs output channel indices, written alike
     * @param list<int>            $bands   PEQ band indices 0..6 the step owns
     *
     * @return array{after: array<string, mixed>, bands: list<FittedBand>, base: Response, predicted: Response, warnings: list<string>}
     */
    public static function propose(Response $measured, array $state, array $outputs, array $bands, TargetCurve $target, float $low, float $high): array
    {
        $warnings = [];
        $owned = [];
        foreach ($bands as $n) {
            $free = true;
            foreach ($outputs as $channel) {
                $band = $state['outputs'][$channel - 8]['peq'][$n];
                if (AutoEq::kept($band)) {
                    $warnings[] = AutoEq::keptWarning($channel, $n, $band['type']);
                    $free = false;
                }
            }
            if ($free) {
                $owned[] = $n;
            }
        }
        if ([] === $owned) {
            throw new \RuntimeException('No PEQ band of the range is free for the EQ.');
        }
        // The outputs are written alike, but the measurement holds each one's bands as they are
        $first = $state['outputs'][$outputs[0] - 8];
        foreach (\array_slice($outputs, 1) as $channel) {
            if (self::ownedSettings($state['outputs'][$channel - 8], $owned) !== self::ownedSettings($first, $owned)) {
                $warnings[] = \sprintf('The group EQ bands of %s differ from %s, so the fit starts from those of %s.', Dsp::label($channel), Dsp::label($outputs[0]), Dsp::label($outputs[0]));
            }
        }
        $current = self::bands($first, $owned);
        $base = new Response($measured->freqs, array_map(static fn (float $f, float $db): float => $db - $current->db($f), $measured->freqs, $measured->db));
        $fit = (new PeqFitter())->fit($base, $target, new FitSettings(\count($owned), $low, $high));
        $after = [];
        foreach ($outputs as $channel) {
            foreach ($owned as $k => $n) {
                $current = $state['outputs'][$channel - 8]['peq'][$n];
                $prefix = 'outputs.'.($channel - 8).'.peq.'.$n;
                $after += isset($fit->bands[$k]) ? [
                    $prefix.'.type' => 0,
                    $prefix.'.freq' => $fit->bands[$k]->freq,
                    $prefix.'.q' => $fit->bands[$k]->q,
                    $prefix.'.gain' => $fit->bands[$k]->gain,
                    $prefix.'.bypass' => false,
                ] : [
                    $prefix.'.type' => 0,
                    $prefix.'.freq' => $current['freq'],
                    $prefix.'.q' => $current['q'],
                    $prefix.'.gain' => Scale::PEQ_GAIN_UNITY,
                    $prefix.'.bypass' => true,
                ];
            }
            $after['outputs.'.($channel - 8).'.eq_bypass'] = false;
        }
        $predicted = new Response($base->freqs, array_map(
            static fn (float $f, float $db): float => $db + array_sum(array_map(static fn (FittedBand $b): float => $b->responseAt($f), $fit->bands)),
            $base->freqs, $base->db,
        ));

        return ['after' => $after, 'bands' => $fit->bands, 'base' => $base, 'predicted' => $predicted, 'warnings' => $warnings];
    }

    /**
     * The edges in Hz of the widest coherent run of third octaves, see Transfer::coherentRange().
     *
     * @return array{float, float}
     */
    public static function range(Transfer $t): array
    {
        $range = $t->coherentRange() ?? throw new \RuntimeException('The measurement is coherent nowhere. Measure louder or closer.');
        $hz = array_column($t->bands, 'hz', 'label');

        return [max(20.0, $hz[$range['from']] / 2 ** (1 / 6)), min(20000.0, $hz[$range['to']] * 2 ** (1 / 6))];
    }

    /**
     * The passband in Hz of a group between its outputs' own pass filters: the highest HPF corner and the lowest LPF
     * corner over the outputs. A side no output filters stays null, open: the tops on the 8x8, or a DCX output whose
     * crossover the state does not hold.
     *
     * @param array<string, mixed> $state
     * @param list<int>            $outputs output channel indices
     *
     * @return array{?float, ?float}
     */
    public static function passband(array $state, array $outputs): array
    {
        [$low, $high] = [null, null];
        foreach ($outputs as $channel) {
            $output = $state['outputs'][$channel - 8];
            foreach (['hpf', 'lpf'] as $key) {
                $filter = $output[$key] ?? null;
                if (!\is_array($filter) || 0 === (int) ($filter['slope'] ?? 0)) {
                    continue;
                }
                $hz = Scale::indexToHz((int) $filter['freq']);
                if ('hpf' === $key) {
                    $low = max($low ?? $hz, $hz);
                } else {
                    $high = min($high ?? $hz, $hz);
                }
            }
        }

        return [$low, $high];
    }

    /**
     * A coherent range clipped to a passband, so neither the EQ fit nor the level fills a pass filter's slope.
     * Refuses when less than an octave remains.
     *
     * @param array{float, float}   $range    coherent range in Hz, see range()
     * @param array{?float, ?float} $passband see passband()
     *
     * @return array{float, float}
     */
    public static function clip(array $range, array $passband, string $group): array
    {
        $clipped = [max($range[0], $passband[0] ?? $range[0]), min($range[1], $passband[1] ?? $range[1])];
        if ($clipped[1] < 2 * $clipped[0]) {
            throw new \RuntimeException(\sprintf('%s is coherent from %.0f to %.0f Hz, which leaves less than an octave between its own pass filters (HPF %s, LPF %s). Measure louder or closer, or check the filters.', $group, $range[0], $range[1], null === $passband[0] ? 'off' : Scale::formatHz($passband[0]), null === $passband[1] ? 'off' : Scale::formatHz($passband[1])));
        }

        return $clipped;
    }

    /**
     * The given PEQ bands of an output as they act now, EQ Bypass included.
     *
     * @param array<string, mixed> $output
     * @param list<int>            $bands
     */
    public static function bands(array $output, array $bands): Chain
    {
        $only = ['peq' => array_map(
            static fn (int|string $n): array => ['bypass' => true] + $output['peq'][$n],
            array_keys($output['peq']),
        ), 'eq_bypass' => $output['eq_bypass'] ?? false];
        foreach ($bands as $n) {
            $only['peq'][$n] = $output['peq'][$n];
        }

        return Chain::output($only);
    }

    /**
     * What the owned bands of an output and its EQ Bypass are set to, for comparing outputs.
     *
     * @param array<string, mixed> $output
     * @param list<int>            $owned
     *
     * @return array{bool, list<list<mixed>>}
     */
    private static function ownedSettings(array $output, array $owned): array
    {
        $settings = [];
        foreach ($owned as $n) {
            $band = $output['peq'][$n];
            $settings[] = [$band['type'], $band['freq'], $band['q'], $band['gain'], $band['bypass']];
        }

        return [(bool) ($output['eq_bypass'] ?? false), $settings];
    }
}
