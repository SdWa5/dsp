<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;

/**
 * The takes of one box or one group of sets: per mic the transfer magnitude against the reference input, one line
 * per set, with the zoom of the set's evaluated range and the coherence under it.
 *
 * A set is a take or its repeats <set>-r1 … -rN (HallTakes::sets()). A set of several takes draws their mean with a
 * ±1 SD band (sample SD over the takes per third-octave band), a set of one take its line alone.
 */
final class GroupSection implements HallSection
{
    /**
     * @param string $pattern regex of the set names; an empty match list gives a note
     */
    public function __construct(
        private readonly string $id,
        private readonly string $title,
        private readonly string $pattern,
        private readonly string $about = '',
    ) {
    }

    public function claims(string $name): bool
    {
        return 1 === preg_match($this->pattern, HallTakes::set($name));
    }

    public function build(HallTakes $takes): array
    {
        $section = Sections::section(
            $this->id,
            $this->title,
            trim($this->about.' One panel per mic, one line per set: the level at the mic against the reference loopback (upper chart), the zoom of the evaluated range where the section has one, and the coherence γ² (lower chart). A set of repeats draws their mean with the ±1 SD band of the takes: a thin band means the takes repeat. Bold where γ² reaches 0.5, faded where the mic hears mostly room noise; bands fade outside the evaluated range.'),
            \sprintf('measure with --reference=6: each mic input against input 6, which records the reference output (Out7) straight from the 8x8, so the 8x8 test tone and the trim drop out and the curve is the path from the 8x8 output to the mic, at the take\'s trim. Third-octave bands from the transfer function measure stores per input; γ² %.1f the mark. A set is <set>-r1 … -rN of take-ways.sh: per band the mean dB of its takes, band = mean ± s, s the sample standard deviation (n − 1), and the mean γ². Evaluated range: %s to %s for the subs (high-pass of OUT3 to past the 185 Hz low-pass), %s to %s for the tops (one octave around the DCX crossover at 2.5 kHz), %s to %s for the stack (one octave around the subs\' low-pass); zoom below the full chart, linked by dashed zoom lines.', HallTakes::COHERENT, ...self::ranges()),
        );
        $sets = $takes->sets($this->pattern);
        if ([] === $sets) {
            return [...$section, 'note' => 'No such takes in these directories.'];
        }
        $names = array_merge(...array_values($sets));
        $range = HallCharts::range((string) array_key_first($sets));
        $legend = $list = $peaks = [];
        $clipped = 0;
        $series = [];
        $banded = false;
        $i = 0;
        foreach ($sets as $set => $members) {
            $color = HallCharts::color($i++);
            $legend[] = Sections::key($color, 1 === \count($members) ? $set : \sprintf('%s, mean of %d takes', $set, \count($members)));
            foreach (HallTakes::MICS as $input => $mic) {
                $bands = $takes->setTransfer($members, $input);
                $band = HallCharts::sdBand($bands);
                $banded = $banded || null !== $band;
                $series[$input][] = [
                    'curve' => HallCharts::transferCurve($bands),
                    'coherence' => HallCharts::coherenceCurve($bands),
                    'color' => $color,
                    'band' => $band,
                ];
            }
            foreach ($members as $name) {
                $parts = [];
                foreach (HallTakes::MICS as $input => $mic) {
                    $transfer = $takes->transfer($name, $input);
                    $levels = $takes->levels($name, $input);
                    $peaks[] = $levels['peak'] ?? null;
                    $clipped += $levels['clipped'] ?? 0;
                    $span = HallCharts::coherentSpan(HallCharts::transferCurve($transfer['bands'] ?? []));
                    $parts[] = \sprintf(
                        '%s peak %s dBFS, %s, delay %s',
                        $mic,
                        HallCharts::db($levels['peak'] ?? null),
                        null === $span ? 'nothing coherent' : 'coherent '.HallCharts::hz($span[0]).' to '.HallCharts::hz($span[1]),
                        null === ($transfer['delay_ms'] ?? null) ? 'no clear peak' : \sprintf('%.2f ms', $transfer['delay_ms']),
                    );
                }
                $list[] = \sprintf('%s at %s dB, played %s: %s.', $name, HallCharts::db($takes->trim($name), 0), implode(', ', $takes->takes[$name]['played'] ?? []), implode('; ', $parts));
            }
        }
        $panels = [];
        foreach (HallTakes::MICS as $input => $mic) {
            $panels[] = ['title' => $mic, 'svg' => HallCharts::transferPanel($series[$input], $range)];
        }
        $peaks = array_values(array_filter($peaks, static fn (?float $p): bool => null !== $p));
        $result = \sprintf(
            '%d %s; %s%s.',
            \count($names),
            1 === \count($names) ? 'take' : 'takes',
            0 === $clipped ? 'none clips' : $clipped.' clipped samples',
            [] === $peaks ? '' : \sprintf(', mic peaks %s to %s dBFS', HallCharts::db(min($peaks)), HallCharts::db(max($peaks))),
        );

        return [
            ...$section,
            'result' => $result,
            'panels' => $panels,
            'legend' => [
                ...$legend,
                ...($banded ? [Sections::key(SessionCharts::MARK, '±1 SD band of a set\'s takes', 'range')] : []),
                Sections::key(SessionCharts::MARK.SessionCharts::FADED, 'γ² below 0.5'.(null === $range ? '' : ', or outside the evaluated range')),
                Sections::key(SessionCharts::MARK, null === $range ? 'γ² 0.5' : \sprintf('γ² 0.5; evaluated range %s to %s', HallCharts::hz($range[0]), HallCharts::hz($range[1])), 'dash'),
            ],
            'list' => [...$list, ...$takes->logFor($names)],
            'takes' => $names,
        ];
    }

    /**
     * The evaluated ranges for the method text: subs, tops, stack, each from and to.
     *
     * @return list<string>
     */
    private static function ranges(): array
    {
        return array_map(HallCharts::hz(...), [...HallCharts::SUB_BAND, ...HallCharts::TOP_CROSSOVER, ...HallCharts::SUB_CROSSOVER]);
    }
}
