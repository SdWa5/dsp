<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;

final class ResolutionSection implements HallSection
{
    public const ID = 'resolution-check';

    public function claims(string $name): bool
    {
        return false;
    }

    public function build(HallTakes $takes): array
    {
        $section = Sections::section(
            self::ID,
            'Resolution check',
            '',
            'tools/hall/hires.py compares the measured WAV transfer power with the stored mic-level bands. It fits an additive offset only on third octaves shared by the repeats’ stored coherent ranges and the WAV transfer with γ² ≥ 0.5. Max and RMS use those same bands. A star marks a maximum above 1.5 dB.',
        );
        $comparison = $takes->hires->comparison ?? [];
        if ([] === $comparison) {
            return [...$section, 'note' => 'No high-resolution comparison fixture in these directories.'];
        }
        $rows = [];
        $flagged = $upper = 0;
        $maximum = $highMaximum = 0.0;
        foreach ($comparison as $set => $mics) {
            $row = [$set, $takes->place($takes->sets()[$set][0] ?? $set)];
            $finding = $highFinding = false;
            foreach (array_keys(HallTakes::MICS) as $input) {
                $values = $mics['M'.$input] ?? null;
                if (null === $values || null === $values['max_db']) {
                    $row[] = '—';
                    continue;
                }
                $maximum = max($maximum, $values['max_db']);
                $band = (string) $values['max_band'];
                $hz = (float) $band * (str_ends_with($band, 'kHz') ? 1000 : 1);
                if ($input > 1 && $hz >= 3000) {
                    $highMaximum = max($highMaximum, $values['max_db']);
                    $highFinding = $highFinding || $values['finding'];
                }
                $finding = $finding || $values['finding'];
                $row[] = \sprintf(
                    'Offset %+.2f dB; max %.2f dB at %s%s; RMS %.2f dB; %d bands',
                    $values['offset_db'],
                    $values['max_db'],
                    $band,
                    $values['finding'] ? ' ★' : '',
                    $values['rms_db'],
                    $values['bands'],
                );
            }
            $flagged += (int) $finding;
            $upper += (int) ($highFinding && 'match' !== $set);
            $rows[] = $row;
        }

        $read = \sprintf('%d of %d sets exceeded 1.5 dB. The largest residual was %.2f dB. ', $flagged, \count($rows), $maximum);
        $read .= \sprintf(
            'On M2 and M3, the WAV line and stored band dots may differ by up to %.1f dB above 3 kHz in this comparison. Both remain visible. ',
            $highMaximum,
        );
        if (isset($comparison['match'], $comparison['skram-2'])) {
            $bass = $comparison['skram-2']['M3'];
            $match = $comparison['match']['M2'];
            $read .= \sprintf(
                '%d flagged sets other than the calibration match peak above 3 kHz on M2 or M3, the far and off-axis mics. Air and changes over time can reduce coherence at those positions. The calibration match peaks at %s on M2, and skram-2 M3 peaks at %s (%.2f dB). ',
                $upper,
                $match['max_band'],
                $bass['max_band'],
                $bass['max_db'],
            );
        }

        return [
            ...$section,
            'read' => trim($read),
            'table' => ['head' => ['Take set', 'Mics at', 'M1', 'M2', 'M3'], 'rows' => $rows],
        ];
    }
}
