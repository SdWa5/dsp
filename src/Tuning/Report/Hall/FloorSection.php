<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;

/**
 * Noise floors: the takes without a signal from the speaker, as band levels at every mic.
 */
final class FloorSection implements HallSection
{
    /** silence-*, the mic check, and takes whose box got no signal (-nosignal) */
    public const TAKES = '/^(silence-.+|mic-check|.+-nosignal)$/';

    public function claims(string $name): bool
    {
        return 1 === preg_match(self::TAKES, $name);
    }

    public function build(HallTakes $takes): array
    {
        $section = Sections::section(
            'floors',
            'Noise floors',
            'The band levels with nothing playing through the speaker, one line per take. Every speaker take below is only readable where it stands clearly above these lines.',
            'Takes silence-* and mic-check record the mics with the outputs playing the analog inputs, which carry nothing; a -nosignal take played an output that reached no amplifier. The mic check also has someone speak at each mic in turn, so the result leaves it out. Third-octave band levels in dBFS of each mic input; RMS over the whole recording.',
        );
        $names = $takes->named(self::TAKES);
        if ([] === $names) {
            return [...$section, 'note' => 'No silence takes in these directories.'];
        }
        $spots = $takes->spots($names);
        $panels = $legend = $list = $means = [];
        foreach ($names as $i => $name) {
            $legend[] = Sections::key(HallCharts::color($i), $name);
            $rms = [];
            foreach ($spots as $input => $mic) {
                $rms[$mic] = $takes->levels($name, $input)['rms'] ?? null;
            }
            $known = array_filter($rms, static fn (?float $v): bool => null !== $v);
            if ('mic-check' !== $name) {
                $means[$name] = [] === $known ? null : array_sum($known) / \count($known);
            }
            $list[] = $name.': RMS '.implode(', ', array_map(static fn (string $mic, ?float $db): string => $mic.' '.HallCharts::db($db).' dBFS', array_keys($rms), $rms)).'.';
        }
        foreach ($spots as $input => $mic) {
            $series = [];
            foreach ($names as $i => $name) {
                $series[] = ['curve' => HallCharts::transferCurve($takes->bands($name, $input) ?? []), 'color' => HallCharts::color($i)];
            }
            $panels[] = ['title' => $mic, 'svg' => HallCharts::curveChart($series, 'dBFS')];
        }
        $means = array_filter($means, static fn (?float $v): bool => null !== $v);
        asort($means);
        $result = \sprintf(
            'Quietest %s, loudest %s: %s dB apart on the mean RMS of the mics.',
            array_key_first($means),
            array_key_last($means),
            \sprintf('%.1f', end($means) - reset($means)),
        );

        return [...$section, 'result' => $result, 'panels' => $panels, 'legend' => $legend, 'list' => [...$list, ...$takes->logFor($names)], 'takes' => $names];
    }
}
