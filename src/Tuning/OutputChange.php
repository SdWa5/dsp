<?php

namespace App\Tuning;

use App\Filter\Chain;
use App\Filter\Section;
use App\Measurement\Levels;
use App\Protocol\Scale;

/**
 * What changing outputs from their settings before to after does to the sound of a group: the mean over the
 * outputs of H_after(f) / H_before(f), where H is the output's chain (Chain::output(): PEQ with EQ Bypass, HPF,
 * LPF, delay and polarity) times its gain. An output that is muted before counts as unchanged, and compressor
 * fields are ignored.
 *
 * One model covers every step of a tuning session: delay and polarity (align), gain (level), PEQ bands (eq,
 * system) and an allpass in place of the band it replaces (phase).
 */
final readonly class OutputChange implements Section
{
    /** @var list<array{Chain, float, Chain, float}|null> per output the chain and linear gain before and after, null when unchanged */
    private array $outputs;

    /**
     * @param list<array{before: array<string, mixed>, after: array<string, mixed>}> $outputs
     */
    public function __construct(array $outputs)
    {
        $this->outputs = array_map(
            static fn (array $output): ?array => $output['before'] == $output['after'] ? null : [
                Chain::output($output['before']), self::linear($output['before']),
                Chain::output($output['after']), self::linear($output['after']),
            ],
            $outputs,
        );
    }

    /**
     * The change of the given outputs that $changes make to $state.
     *
     * @param array<string, mixed>                                   $state
     * @param list<int>                                              $outputs output channel indices
     * @param list<array{path: string, before: mixed, after: mixed}> $changes
     */
    public static function of(array $state, array $outputs, array $changes): self
    {
        $pairs = [];
        foreach ($outputs as $channel) {
            $prefix = 'outputs.'.($channel - 8).'.';
            $before = $state['outputs'][$channel - 8];
            $after = $before;
            foreach ($changes as $change) {
                if (str_starts_with($change['path'], $prefix)) {
                    self::assign($after, explode('.', substr($change['path'], \strlen($prefix))), $change['after']);
                }
            }
            $pairs[] = ['before' => $before, 'after' => $after];
        }

        return new self($pairs);
    }

    public function at(float $hz): array
    {
        if ([] === $this->outputs) {
            return [1.0, 0.0];
        }
        [$re, $im] = [0.0, 0.0];
        foreach ($this->outputs as $output) {
            if (null === $output) {
                ++$re;
                continue;
            }
            [$before, $gainBefore, $after, $gainAfter] = $output;
            [$br, $bi] = $before->at($hz);
            [$br, $bi] = [$br * $gainBefore, $bi * $gainBefore];
            $norm = $br * $br + $bi * $bi;
            if ($norm < 1e-24) {
                ++$re;
                continue;
            }
            [$ar, $ai] = $after->at($hz);
            [$ar, $ai] = [$ar * $gainAfter, $ai * $gainAfter];
            $re += ($ar * $br + $ai * $bi) / $norm;
            $im += ($ai * $br - $ar * $bi) / $norm;
        }
        $count = \count($this->outputs);

        return [$re / $count, $im / $count];
    }

    /**
     * The magnitude of the change at $hz in dB.
     */
    public function db(float $hz): float
    {
        [$re, $im] = $this->at($hz);

        return Levels::db(sqrt($re * $re + $im * $im));
    }

    /**
     * @param array<string, mixed> $output
     */
    private static function linear(array $output): float
    {
        return 10 ** (Scale::gainToDb((int) ($output['gain'] ?? Scale::GAIN_UNITY)) / 20);
    }

    /**
     * Writes $value at the nested $keys of $target.
     *
     * @param array<array-key, mixed> $target
     * @param list<string>            $keys
     */
    private static function assign(array &$target, array $keys, mixed $value): void
    {
        $key = array_shift($keys);
        if (null === $key) {
            return;
        }
        if ([] === $keys) {
            $target[$key] = $value;

            return;
        }
        if (!\is_array($target[$key] ?? null)) {
            $target[$key] = [];
        }
        self::assign($target[$key], $keys, $value);
    }
}
