<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;

/**
 * Bench loopbacks: each output of the 8x8 against the reference output, both cabled straight back into the
 * interface, as the difference of their third-octave bands.
 */
final class BenchSection implements HallSection
{
    /** b<n>-out<k>-vs-out<r> */
    public const TAKES = '/^b\d+-(out\d+)-vs-(out\d+)$/';

    public function claims(string $name): bool
    {
        return 1 === preg_match(self::TAKES, $name);
    }

    public function build(HallTakes $takes): array
    {
        $section = Sections::section(
            'bench',
            'Bench loopbacks',
            'One line per output: its band level minus that of the reference output, both played at the same time and cabled straight back into the interface. A flat line at 0 dB is a clean path.',
            'Takes b1-out<k>-vs-out<r>: measure plays out<k> and the reference output with the 8x8 B1-neutral, the cable of out<k> into one input, the reference into another. Each band of the first input minus the same band of the second; the RMS difference is that of the whole recordings.',
        );
        $names = $takes->named(self::TAKES);
        if ([] === $names) {
            return [...$section, 'note' => 'No bench takes in these directories.'];
        }
        $series = $legend = $list = $rms = [];
        $clipped = 0;
        foreach ($names as $i => $name) {
            $inputs = array_map('intval', array_keys($takes->takes[$name]['channels']));
            $reference = (int) ($takes->takes[$name]['reference_input'] ?? ([] === $inputs ? 0 : max($inputs)));
            $others = array_diff($inputs, [$reference]);
            if (1 !== preg_match(self::TAKES, $name, $m) || [] === $others) {
                $list[] = $name.': needs two inputs, skipped.';
                continue;
            }
            $measured = min($others);
            $curve = HallCharts::difference($takes->bands($name, $measured) ?? [], $takes->bands($name, $reference) ?? []);
            $color = HallCharts::color($i);
            $series[] = ['curve' => $curve, 'color' => $color];
            $label = ucfirst($m[1]);
            $legend[] = Sections::key($color, $label);
            $rms[$label] = ($takes->levels($name, $measured)['rms'] ?? 0.0) - ($takes->levels($name, $reference)['rms'] ?? 0.0);
            $clipped += ($takes->levels($name, $measured)['clipped'] ?? 0) + ($takes->levels($name, $reference)['clipped'] ?? 0);
            $values = array_column($curve, 1);
            $list[] = \sprintf(
                '%s: In%d minus In%d (%s): RMS %s dB%s.',
                $name,
                $measured,
                $reference,
                ucfirst($m[2]),
                HallCharts::db($rms[$label]),
                [] === $values ? '' : \sprintf(', bands from %s to %s dB', HallCharts::db(min($values)), HallCharts::db(max($values))),
            );
        }
        if ([] === $rms) {
            return [...$section, 'note' => 'No bench take with two inputs in these directories.', 'list' => $list];
        }
        $result = \sprintf(
            'Every output within %s to %s dB of the reference by RMS; %s.',
            HallCharts::db(min($rms)),
            HallCharts::db(max($rms)),
            0 === $clipped ? 'no input clips' : $clipped.' clipped samples',
        );

        return [...$section, 'result' => $result, 'svg' => HallCharts::curveChart($series, zero: true), 'legend' => $legend, 'list' => [...$list, ...$takes->logFor($names)], 'takes' => $names];
    }
}
