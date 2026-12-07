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
 * allpass filter (types 3 to 6) are left alone and named in a warning.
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
            $band = $state['outputs'][$outputs[0] - 8]['peq'][$n];
            if (AutoEq::kept($band)) {
                $warnings[] = AutoEq::keptWarning($outputs[0], $n, $band['type']);
                continue;
            }
            $owned[] = $n;
        }
        if ([] === $owned) {
            throw new \RuntimeException('No PEQ band of the range is free for the EQ.');
        }
        $current = self::chain($state['outputs'][$outputs[0] - 8], $owned);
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
     * The given PEQ bands of an output as they act now.
     *
     * @param array<string, mixed> $output
     * @param list<int>            $bands
     */
    private static function chain(array $output, array $bands): Chain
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
}
