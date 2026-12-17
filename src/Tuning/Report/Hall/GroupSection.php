<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;

/**
 * The takes of one box or one group of takes: per mic the transfer magnitude against the reference input, with its
 * coherence under it.
 */
final class GroupSection implements HallSection
{
    /**
     * @param string $pattern regex of the take names; an empty match list gives a note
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
        return 1 === preg_match($this->pattern, $name);
    }

    public function build(HallTakes $takes): array
    {
        $section = Sections::section(
            $this->id,
            $this->title,
            trim($this->about.' One panel per mic, one line per take: the level at the mic against the reference loopback (upper chart) and the coherence γ² (lower chart). Bold where γ² reaches 0.5, faded where the mic hears mostly room noise.'),
            \sprintf('measure with --reference=6: each mic input against input 6, which records the reference output (Out7) straight from the 8x8, so the 8x8 test tone and the trim drop out and the curve is the path from the 8x8 output to the mic, at the take\'s trim. Third-octave bands from the transfer function measure stores per input; γ² %.1f the mark.', HallTakes::COHERENT),
        );
        $names = $takes->named($this->pattern);
        if ([] === $names) {
            return [...$section, 'note' => 'No such takes in these directories.'];
        }
        $legend = $list = $peaks = [];
        $clipped = 0;
        $series = [];
        foreach ($names as $i => $name) {
            $color = HallCharts::color($i);
            $legend[] = Sections::key($color, $name);
            $parts = [];
            foreach (HallTakes::MICS as $input => $mic) {
                $transfer = $takes->transfer($name, $input);
                $levels = $takes->levels($name, $input);
                $curve = HallCharts::transferCurve($transfer['bands'] ?? []);
                $series[$input][] = [
                    'curve' => $curve,
                    'coherence' => HallCharts::coherenceCurve($transfer['bands'] ?? []),
                    'color' => $color,
                ];
                $peaks[] = $levels['peak'] ?? null;
                $clipped += $levels['clipped'] ?? 0;
                $span = HallCharts::coherentSpan($curve);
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
        $panels = [];
        foreach (HallTakes::MICS as $input => $mic) {
            $panels[] = ['title' => $mic, 'svg' => HallCharts::transferPanel($series[$input])];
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
            'legend' => [...$legend, Sections::key(SessionCharts::MARK.SessionCharts::FADED, 'γ² below 0.5'), Sections::key(SessionCharts::MARK, 'γ² 0.5', 'dash')],
            'list' => [...$list, ...$takes->logFor($names)],
            'takes' => $names,
        ];
    }
}
