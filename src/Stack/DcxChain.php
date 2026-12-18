<?php

declare(strict_types=1);

namespace App\Stack;

use App\Dcx\DcxBridge;
use App\Filter\Biquad;
use App\Filter\Chain;
use App\Filter\Crossover;

/** Linear filters and controls of a saved DCX2496 state. */
final class DcxChain
{
    private const RATE = 96000;

    /**
     * @param array<string, mixed> $values
     */
    public static function input(array $values, string $input): Chain
    {
        $channel = self::channel($values, 'inputs', $input);

        return new Chain(self::eq($channel), delay: self::delayMs($channel) * self::RATE / 1000, rate: self::RATE);
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function output(array $values, int $output): Chain
    {
        $channel = self::channel($values, 'outputs', $output);
        $sections = self::eq($channel);
        $slopes = array_flip(DcxBridge::SLOPES);
        foreach (['highpass' => true, 'lowpass' => false] as $filter => $high) {
            $label = (string) $channel[$filter.'_filter'];
            $slope = $slopes[$label] ?? throw new \InvalidArgumentException('Unknown DCX filter '.$label);
            if (0 !== $slope) {
                $sections[] = new Crossover($slope, (float) $channel[$filter.'_frequency'], $high, self::RATE);
            }
        }

        return new Chain($sections, 'Inverted' === $channel['polarity'], self::delayMs($channel) * self::RATE / 1000, self::RATE);
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function gainDb(array $values, string $input, int $output): float
    {
        return (float) self::channel($values, 'inputs', $input)['gain'] + (float) self::channel($values, 'outputs', $output)['gain'];
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return list<string>
     */
    public static function warnings(array $values, int $output): array
    {
        $channel = self::channel($values, 'outputs', $output);
        $source = (string) $channel['source'];
        $warnings = [];
        if (0.0 !== (float) $channel['phase']) {
            $warnings[] = \sprintf('phase %s° not modelled', (string) $channel['phase']);
        }
        if ('Sum' === $source) {
            $warnings[] = 'source Sum not modelled';
        }
        foreach (['input '.$source => self::channel($values, 'inputs', $source), 'output '.$output => $channel] as $label => $settings) {
            foreach (self::activeEq($settings) as $number => $band) {
                if (self::isFirstOrderShelf($band)) {
                    $warnings[] = \sprintf('DCX %s EQ %d: 6 dB shelf not modelled', $label, $number);
                }
            }
        }

        return $warnings;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    public static function channel(array $values, string $group, int|string $number): array
    {
        $channel = $values[$group][$number] ?? null;
        if (!\is_array($channel)) {
            throw new \InvalidArgumentException(\sprintf('Missing DCX %s channel %s.', $group, $number));
        }

        return $channel;
    }

    /**
     * @param array<string, mixed> $channel
     *
     * @return array<int, array<string, mixed>>
     */
    public static function activeEq(array $channel): array
    {
        $bands = [];
        if ($channel['eq_on']) {
            for ($number = 1; $number <= (int) $channel['eq_number']; ++$number) {
                $band = $channel['eqs'][$number] ?? null;
                if (\is_array($band)) {
                    $bands[$number] = $band;
                }
            }
        }

        return $bands;
    }

    /** @param array<string, mixed> $channel */
    public static function delayMs(array $channel): float
    {
        return $channel['delay_on'] ? (float) $channel['delay_ms'] : 0.0;
    }

    /**
     * @param array<string, mixed> $channel
     *
     * @return list<Biquad>
     */
    private static function eq(array $channel): array
    {
        $types = array_flip(DcxBridge::PEQ_TYPES);
        $sections = [];
        foreach (self::activeEq($channel) as $band) {
            $label = (string) $band['type'];
            $type = $types[$label] ?? throw new \InvalidArgumentException('Unknown DCX EQ type '.$label);
            if (!self::isFirstOrderShelf($band)) {
                $sections[] = Biquad::peq($type, (float) $band['frequency'], (float) $band['gain'], (float) $band['q'], self::RATE);
            }
        }

        return $sections;
    }

    /** @param array<string, mixed> $band */
    private static function isFirstOrderShelf(array $band): bool
    {
        return '6dB' === $band['shelving'] && \in_array($band['type'], ['Low Shelv', 'High Shelv'], true);
    }
}
