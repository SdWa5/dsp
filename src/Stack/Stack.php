<?php

declare(strict_types=1);

namespace App\Stack;

use App\Filter\Chain;
use App\Protocol\Scale;

/** Connects labelled 8x8 outputs to DCX ways or directly to the stack. */
final class Stack
{
    /**
     * @param list<StackPath> $paths
     * @param list<string>    $muted
     * @param list<string>    $warnings
     */
    private function __construct(
        private readonly array $paths,
        private readonly array $muted,
        private readonly array $warnings,
    ) {
    }

    /**
     * @param array<string, mixed>      $device
     * @param array<string, mixed>|null $dcxValues
     * @param array<string, string>     $feed
     * @param array<string, string>     $labels
     */
    public static function build(array $device, ?array $dcxValues, array $feed, array $labels): self
    {
        foreach ($feed as $out => $input) {
            self::outputNumber($out);
            if (!\in_array($input, ['A', 'B', 'C'], true)) {
                throw new \InvalidArgumentException(\sprintf('Invalid DCX feed %s:%s.', $out, $input));
            }
            if (null === $dcxValues) {
                throw new \InvalidArgumentException(\sprintf('DCX feed %s:%s requires saved DCX values.', $out, $input));
            }
        }

        $paths = $muted = $warnings = [];
        foreach ($labels as $out => $label) {
            $number = self::outputNumber($out);
            $settings = $device['outputs'][$number - 1] ?? null;
            if (!\is_array($settings)) {
                throw new \InvalidArgumentException('Missing 8x8 output '.$out);
            }
            if ($settings['mute'] ?? false) {
                $muted[] = $label.' (8x8 OUT'.$number.')';

                continue;
            }

            $chain = Chain::output($settings);
            $gain = Scale::gainToDb((int) $settings['gain']);
            $rows = [StackPath::deviceRow($number, $settings, $chain, $gain)];
            $source = $feed[$out] ?? null;
            if (null === $dcxValues || null === $source) {
                $paths[] = new StackPath($label, $number, null, [$chain], $gain, [], $rows);

                continue;
            }

            $dcxInput = DcxChain::channel($dcxValues, 'inputs', $source);
            if ($dcxInput['mute']) {
                $muted[] = $label.' (DCX input '.$source.')';

                continue;
            }

            $inputChain = DcxChain::input($dcxValues, $source);
            $rows[] = StackPath::dcxRow('DCX input '.$source, $dcxInput);
            foreach ((array) $dcxValues['outputs'] as $key => $dcxOutput) {
                if ($source !== $dcxOutput['source']) {
                    continue;
                }
                $pathLabel = $label.' · '.$dcxOutput['channel_name'];
                if ($dcxOutput['mute']) {
                    $muted[] = $pathLabel.' (DCX output '.$key.')';

                    continue;
                }

                $outputNumber = (int) $key;
                $paths[] = new StackPath(
                    $pathLabel,
                    $number,
                    $outputNumber,
                    [$chain, $inputChain, DcxChain::output($dcxValues, $outputNumber)],
                    $gain + DcxChain::gainDb($dcxValues, $source, $outputNumber),
                    DcxChain::warnings($dcxValues, $outputNumber),
                    [...$rows, StackPath::dcxRow('DCX output '.$outputNumber, $dcxOutput)],
                );
            }
        }
        foreach ((array) ($dcxValues['outputs'] ?? []) as $key => $output) {
            if ('Sum' === $output['source']) {
                $warnings[] = \sprintf('DCX output %s (%s): source Sum not modelled', $key, $output['channel_name']);
            }
        }

        return new self($paths, $muted, $warnings);
    }

    /** @return list<StackPath> */
    public function paths(): array
    {
        return $this->paths;
    }

    /** @return list<string> */
    public function muted(): array
    {
        return $this->muted;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    private static function outputNumber(string $out): int
    {
        if (1 !== preg_match('/^out([1-8])$/D', $out, $match)) {
            throw new \InvalidArgumentException('Invalid 8x8 output '.$out);
        }

        return (int) $match[1];
    }
}
