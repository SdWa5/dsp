<?php

declare(strict_types=1);

namespace App\Stack;

use App\Filter\Chain;
use App\Model\Compressor;
use App\Protocol\Labels;
use App\Protocol\Scale;

/** One series path from an 8x8 output to a speaker way. */
final readonly class StackPath
{
    /**
     * @param list<Chain>                 $chains
     * @param list<string>                $warnings
     * @param list<array<string, string>> $settings
     */
    public function __construct(
        public string $label,
        public int $output,
        public ?int $dcxOutput,
        array $chains,
        public float $gainDb,
        public array $warnings,
        private array $settings,
    ) {
        $this->chain = new Chain($chains);
        $delay = 0.0;
        $inverted = false;
        foreach ($chains as $chain) {
            $delay += $chain->delay * 1000 / $chain->rate;
            $inverted = $inverted !== $chain->inverted;
        }
        $this->totalDelayMs = $delay;
        $this->inverted = $inverted;
    }

    private Chain $chain;
    private float $totalDelayMs;
    public bool $inverted;

    /** Magnitude with all path gains included. */
    public function db(float $hz): float
    {
        return $this->chain->db($hz) + $this->gainDb;
    }

    /** Wrapped phase, with the path's pure delay removed by default. */
    public function degrees(float $hz, bool $withDelay = false): float
    {
        $degrees = $this->chain->degrees($hz);
        if ($withDelay || 0.0 === $this->totalDelayMs) {
            return $degrees;
        }

        $angle = deg2rad($degrees + 360 * $hz * $this->totalDelayMs / 1000);

        return rad2deg(atan2(sin($angle), cos($angle)));
    }

    /** Total enabled delay across the path. */
    public function delayMs(): float
    {
        return $this->totalDelayMs;
    }

    /** @return list<array<string, string>> */
    public function rows(): array
    {
        return [...$this->settings, [
            'stage' => 'Total',
            'gain' => round($this->gainDb, 2).' dB',
            'polarity' => $this->inverted ? 'Inverted' : 'Normal',
            'phase' => '—',
            'delay' => \sprintf('%.2f ms', $this->totalDelayMs),
            'hpf' => '—',
            'lpf' => '—',
            'eq' => '—',
            'limiter' => '—',
        ]];
    }

    /**
     * @param array<string, mixed> $output
     *
     * @return array<string, string>
     */
    public static function deviceRow(int $number, array $output, Chain $chain, float $gain): array
    {
        $bands = [];
        if (!($output['eq_bypass'] ?? false)) {
            foreach ((array) ($output['peq'] ?? []) as $band) {
                $type = (int) $band['type'];
                if (!($band['bypass'] ?? false) && ($type > 2 || Scale::PEQ_GAIN_UNITY !== (int) $band['gain'])) {
                    $bands[] = \sprintf(
                        '%s at %s Hz, %s dB, Q %s',
                        Labels::PEQ_TYPES[$type],
                        self::hz(Scale::indexToHz((int) $band['freq'])),
                        Scale::peqGainToDb((int) $band['gain']),
                        \sprintf('%.2f', Scale::indexToQ((int) $band['q'])),
                    );
                }
            }
        }

        return [
            'stage' => '8x8 OUT'.$number,
            'gain' => $gain.' dB',
            'polarity' => $chain->inverted ? 'Inverted' : 'Normal',
            'phase' => '—',
            'delay' => \sprintf('%d samples (%.2f ms)', $chain->delay, $chain->delay * 1000 / $chain->rate),
            'hpf' => self::deviceFilter((array) ($output['hpf'] ?? [])),
            'lpf' => self::deviceFilter((array) ($output['lpf'] ?? [])),
            'eq' => [] === $bands ? '—' : implode(' · ', $bands),
            'limiter' => self::deviceLimiter((array) ($output['comp'] ?? [])),
        ];
    }

    /**
     * @param array<string, mixed> $channel
     *
     * @return array<string, string>
     */
    public static function dcxRow(string $stage, array $channel): array
    {
        $bands = [];
        foreach (DcxChain::activeEq($channel) as $band) {
            $bands[] = \sprintf(
                '%s (%s) at %s Hz, %s dB, Q %s',
                $band['type'], $band['shelving'], $band['frequency'], $band['gain'], $band['q'],
            );
        }

        return [
            'stage' => $stage,
            'gain' => $channel['gain'].' dB',
            'polarity' => (string) ($channel['polarity'] ?? '—'),
            'phase' => isset($channel['phase']) ? $channel['phase'].'°' : '—',
            'delay' => \sprintf('%.2f ms', DcxChain::delayMs($channel)),
            'hpf' => self::dcxFilter($channel, 'highpass'),
            'lpf' => self::dcxFilter($channel, 'lowpass'),
            'eq' => [] === $bands ? '—' : implode(' · ', $bands),
            'limiter' => ($channel['limiter_on'] ?? false)
                ? \sprintf('%s dB, release %s ms', $channel['limiter_threshold'], $channel['limiter_release'])
                : '—',
        ];
    }

    /** @param array<mixed> $filter */
    private static function deviceFilter(array $filter): string
    {
        $slope = (int) ($filter['slope'] ?? 0);

        $label = Labels::SLOPES[$slope] ?? throw new \InvalidArgumentException('Unknown 8x8 filter slope '.$slope);

        return 0 === $slope ? $label : $label.' at '.self::hz(Scale::indexToHz((int) $filter['freq'])).' Hz';
    }

    /**
     * The 8x8's compressor where it can work at all: its ratio, or "Limit", and its threshold.
     *
     * @param array<mixed> $values
     */
    private static function deviceLimiter(array $values): string
    {
        $compressor = new Compressor(ratio: (int) ($values['ratio'] ?? 0), threshold: (int) ($values['threshold'] ?? 220));

        return $compressor->works()
            ? \sprintf('%s at %s dB', Labels::COMP_RATIOS[$compressor->ratio] ?? $compressor->ratio, Scale::thresholdToDb($compressor->threshold))
            : '—';
    }

    /** An 8x8 frequency to 0.1 Hz, as the runbook and the editor give it; the index grid is finer than any decimal. */
    private static function hz(float $hz): string
    {
        return \sprintf('%.1f', $hz);
    }

    /** @param array<string, mixed> $channel */
    private static function dcxFilter(array $channel, string $filter): string
    {
        $label = (string) ($channel[$filter.'_filter'] ?? '—');

        return 'off' === $label || '—' === $label ? $label : $label.' at '.$channel[$filter.'_frequency'].' Hz';
    }
}
