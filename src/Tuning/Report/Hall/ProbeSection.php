<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;

/**
 * Probes: short low-level takes that check whether a way answers at all, drawn as their band level above the
 * noise floor taken last before them.
 */
final class ProbeSection implements HallSection
{
    /** <take>-probe, <take>-probe-<n>, <take>-trace-<n> */
    public const TAKES = '/-(probe(-\d+)?|trace-\d+)$/';

    /** The takes a probe is held against */
    public const SILENCE = '/^silence-.+$/';

    public function claims(string $name): bool
    {
        return 1 === preg_match(self::TAKES, $name);
    }

    public function build(HallTakes $takes): array
    {
        $section = Sections::section(
            'probes',
            'Probes against the noise floor',
            'The band level of each probe minus the noise floor, one line per probe. Bold where the mic hears the played signal (γ² at least 0.5), faded where it hears room noise only. A probe that stays faded everywhere got nothing from the box.',
            \sprintf('Takes <take>-probe* and <take>-trace-*: one way played at a low trim before its real takes. Each band of a mic input minus the same band of the silence take recorded last before the probe (by the take time), or the first one when none is earlier. Coherence from the transfer against the reference input, γ² %.1f the mark.', HallTakes::COHERENT),
        );
        $names = $takes->named(self::TAKES);
        $silences = $takes->named(self::SILENCE);
        if ([] === $names || [] === $silences) {
            return [...$section, 'note' => 'No probes with a silence take in these directories.'];
        }
        $spots = $takes->spots($names);
        $legend = $list = $heard = $silent = [];
        $curves = [];
        foreach ($names as $i => $name) {
            $silence = self::silenceFor($takes, $name, $silences);
            $legend[] = Sections::key(HallCharts::color($i), $name);
            $parts = [];
            $coherent = false;
            foreach ($spots as $input => $mic) {
                $coherence = [];
                foreach ($takes->transfer($name, $input)['bands'] ?? [] as $band) {
                    $coherence[(string) round((float) $band['hz'])] = (float) $band['coherence'];
                }
                $bands = array_map(static fn (array $b): array => $b + ['coherence' => $coherence[(string) round((float) $b['hz'])] ?? 0.0], $takes->bands($name, $input) ?? []);
                $curve = HallCharts::difference($bands, $takes->bands($silence, $input) ?? []);
                $curves[$input][] = ['curve' => $curve, 'color' => HallCharts::color($i)];
                $span = HallCharts::coherentSpan($curve);
                if (null === $span) {
                    $parts[] = \sprintf('%s nothing coherent (γ² at most %.2f)', $mic, [] === $coherence ? 0.0 : max($coherence));
                } else {
                    $coherent = true;
                    $parts[] = \sprintf('%s %s to %s, %s dB above the floor', $mic, HallCharts::hz($span[0]), HallCharts::hz($span[1]), HallCharts::db(HallCharts::coherentMean($curve)));
                }
            }
            if ($coherent) {
                $heard[] = $name;
            } else {
                $silent[] = $name;
            }
            $list[] = \sprintf('%s at %s dB against %s: %s.', $name, HallCharts::db($takes->trim($name), 0), $silence, implode('; ', $parts));
        }
        $panels = [];
        foreach ($spots as $input => $mic) {
            $panels[] = ['title' => $mic, 'svg' => HallCharts::curveChart($curves[$input], zero: true)];
        }
        $result = \sprintf(
            'The box answers in %s%s.',
            [] === $heard ? 'no probe' : implode(', ', $heard),
            [] === $silent ? '' : '; nothing from it in '.implode(', ', $silent),
        );

        return [...$section, 'result' => $result, 'panels' => $panels, 'legend' => [...$legend, Sections::key(SessionCharts::MARK.SessionCharts::FADED, 'γ² below 0.5, room noise')], 'list' => [...$list, ...$takes->logFor($names)], 'takes' => [...$names, ...$silences]];
    }

    /**
     * @param list<string> $silences
     */
    private static function silenceFor(HallTakes $takes, string $name, array $silences): string
    {
        $time = strtotime((string) ($takes->takes[$name]['time'] ?? '')) ?: 0;
        $best = null;
        $bestTime = null;
        foreach ($silences as $silence) {
            $at = strtotime((string) ($takes->takes[$silence]['time'] ?? '')) ?: 0;
            if ($at <= $time && (null === $bestTime || $at > $bestTime)) {
                [$best, $bestTime] = [$silence, $at];
            }
        }

        return $best ?? $silences[0];
    }
}
