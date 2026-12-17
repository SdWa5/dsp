<?php

namespace App\Dcx;

/**
 * A DCX2496 readback as text for people, grouped as the device groups it: setup, inputs A, B, C and Sum, outputs
 * 1 to 6. The editor's DCX2496 page and the table of `sdwa5-dsp:dcx state` print these strings, so both show a
 * value with the same unit and label.
 *
 * A cell is a string or, where one line cannot hold every value, a fold: {"summary": the short form as the CLI
 * prints it, "table": the name of its column set (FOLDS), "rows": list of rows of strings}. The EQ fold lists the
 * bands 1 to eq_number, the ones the device uses; its summary reads "off × 1" while the EQ is off.
 *
 * @phpstan-type Fold array{summary: string, table: string, rows: list<list<string>>}
 * @phpstan-type Row array<string, string|Fold>
 */
final class DcxSheet
{
    /** The setup values in the order of the device's setup menu */
    public const SETUP = [
        'output_config', 'stereolink', 'stereolink_mode', 'crossover_link', 'delay_link', 'delay_correction_on',
        'air_temperature', 'delay_units', 'input_ab_source', 'input_c_gain', 'input_sum_type', 'input_a_sum_gain',
        'input_b_sum_gain', 'input_c_sum_gain', 'mute_outs_when_powered',
    ];

    /** Columns of the input table, the keys of each input row */
    public const INPUT_COLUMNS = ['input', 'gain', 'mute', 'delay', 'eq', 'dynamic_eq'];

    /** Columns of the output table, the keys of each output row */
    public const OUTPUT_COLUMNS = ['output', 'name', 'source', 'gain', 'mute', 'polarity', 'phase', 'delay', 'hpf', 'lpf', 'limiter', 'eq', 'dynamic_eq'];

    /** Column sets of the folds by their table name */
    public const FOLDS = [
        'delay' => ['delay_on', 'long_delay', 'short_delay'],
        'eq' => ['band', 'type', 'frequency', 'gain', 'q', 'shelving'],
        'dynamic_eq' => ['type', 'frequency', 'gain', 'q', 'shelving', 'threshold', 'ratio', 'attack', 'release'],
    ];

    /**
     * @param array{setup: array<string, mixed>, inputs: array<string, array<string, mixed>>, outputs: array<int, array<string, mixed>>} $values DcxState::toArray()
     *
     * @return array{setup: array<string, string>, inputs: list<Row>, outputs: list<Row>}
     */
    public static function of(array $values): array
    {
        $setup = [];
        foreach (self::SETUP as $key) {
            $setup[$key] = self::setupValue($key, $values['setup'][$key] ?? null);
        }
        $inputs = [];
        foreach ($values['inputs'] as $name => $in) {
            $inputs[] = [
                'input' => 'In '.$name,
                'gain' => self::gain($in['gain']),
                'mute' => self::mute($in['mute']),
                'delay' => self::delay($in, false),
                'eq' => self::eq($in),
                'dynamic_eq' => self::dynamicEq($in),
            ];
        }
        $outputs = [];
        foreach ($values['outputs'] as $n => $out) {
            $outputs[] = [
                'output' => 'Out'.$n,
                'name' => self::text($out['channel_name']),
                'source' => self::text($out['source']),
                'gain' => self::gain($out['gain']),
                'mute' => self::mute($out['mute']),
                'polarity' => self::text($out['polarity']),
                'phase' => self::text($out['phase']).'°',
                'delay' => self::delay($out, true),
                'hpf' => \sprintf('%s %s Hz', self::text($out['highpass_filter']), self::text($out['highpass_frequency'])),
                'lpf' => \sprintf('%s %s Hz', self::text($out['lowpass_filter']), self::text($out['lowpass_frequency'])),
                'limiter' => \sprintf('%s · %s · %s ms', self::onOff($out['limiter_on']), self::decibel($out['limiter_threshold']), self::text($out['limiter_release'])),
                'eq' => self::eq($out),
                'dynamic_eq' => self::dynamicEq($out),
            ];
        }

        return ['setup' => $setup, 'inputs' => $inputs, 'outputs' => $outputs];
    }

    /**
     * The short form of a cell: a string as it is, a fold by its summary.
     *
     * @param string|Fold $cell
     */
    public static function summary(string|array $cell): string
    {
        return \is_array($cell) ? $cell['summary'] : $cell;
    }

    private static function setupValue(string $key, mixed $value): string
    {
        return match ($key) {
            'air_temperature' => self::text($value).' °C',
            'input_a_sum_gain', 'input_b_sum_gain', 'input_c_sum_gain' => self::gain($value),
            default => \is_bool($value) ? self::onOff($value) : self::text($value),
        };
    }

    /**
     * Total delay in ms as the CLI prints it; the fold holds the switch and the set distances, the short delay on
     * outputs only.
     *
     * @param array<string, mixed> $channel
     *
     * @return Fold
     */
    private static function delay(array $channel, bool $output): array
    {
        return [
            'summary' => \sprintf('%.3f ms', $channel['delay_ms']),
            'table' => 'delay',
            'rows' => [[
                self::onOff($channel['delay_on']),
                self::text($channel['long_delay']).' cm',
                $output ? self::text($channel['short_delay']).' mm' : '—',
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $channel
     *
     * @return Fold
     */
    private static function eq(array $channel): array
    {
        $rows = [];
        $bands = \is_array($channel['eqs'] ?? null) ? $channel['eqs'] : [];
        for ($band = 1; $band <= (int) $channel['eq_number']; ++$band) {
            $eq = $bands[$band] ?? $bands[(string) $band] ?? null;
            if (!\is_array($eq)) {
                continue;
            }
            $rows[] = [(string) $band, self::text($eq['type']), self::text($eq['frequency']).' Hz', self::gain($eq['gain']), self::text($eq['q']), self::text($eq['shelving'])];
        }

        return ['summary' => self::onOff($channel['eq_on']).' × '.self::text($channel['eq_number']), 'table' => 'eq', 'rows' => $rows];
    }

    /**
     * @param array<string, mixed> $channel
     *
     * @return Fold
     */
    private static function dynamicEq(array $channel): array
    {
        return [
            'summary' => self::onOff($channel['dynamic_eq_on']),
            'table' => 'dynamic_eq',
            'rows' => [[
                self::text($channel['dynamic_eq_type']),
                self::text($channel['dynamic_eq_frequency']).' Hz',
                self::gain($channel['dynamic_eq_gain']),
                self::text($channel['dynamic_eq_q']),
                self::text($channel['dynamic_eq_shelving']),
                self::decibel($channel['dynamic_eq_threshold']),
                self::text($channel['dynamic_eq_ratio']),
                self::text($channel['dynamic_eq_attack']).' ms',
                self::text($channel['dynamic_eq_release']).' ms',
            ]],
        ];
    }

    /** A level change with its sign, "+0.0 dB", "-3.0 dB", as the CLI's gain column */
    private static function gain(mixed $value): string
    {
        return is_numeric($value) ? \sprintf('%+.1f dB', $value) : self::text($value);
    }

    /** A level without a forced sign, "-9.0 dB", for thresholds */
    private static function decibel(mixed $value): string
    {
        return is_numeric($value) ? \sprintf('%.1f dB', $value) : self::text($value);
    }

    private static function mute(mixed $value): string
    {
        return true === $value ? 'muted' : '';
    }

    private static function onOff(mixed $value): string
    {
        return true === $value ? 'on' : 'off';
    }

    /** A value as PHP prints it: 2510.0 as "2510", 20.5 as "20.5", an enum label or "#<raw>" as it is */
    private static function text(mixed $value): string
    {
        return match (true) {
            \is_bool($value) => self::onOff($value),
            \is_scalar($value) => (string) $value,
            default => '—',
        };
    }
}
