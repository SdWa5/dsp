<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;

/**
 * Pairs of takes as the difference of their transfer magnitudes per mic: box against box of the same model, box
 * against box of another model, or the same box raw against its show chain.
 */
final class DifferenceSection implements HallSection
{
    /**
     * @param \Closure(HallTakes): array<string, array{string, string}> $pairs label => [take, take it is held against]
     * @param array{float, float}|null                                  $range evaluated range in Hz for the zoom, null for none
     */
    public function __construct(
        private readonly string $id,
        private readonly string $title,
        private readonly string $about,
        private readonly \Closure $pairs,
        private readonly ?array $range = null,
    ) {
    }

    /**
     * Every <family>-<n> against <family>-<base>, labelled "<Label> <n> − <Label> <base>".
     *
     * @return array<string, array{string, string}>
     */
    public static function family(HallTakes $takes, string $family, string $base, string $label): array
    {
        $pairs = [];
        if (!isset($takes->takes[$family.'-'.$base])) {
            return [];
        }
        foreach ($takes->named('/^'.preg_quote($family, '/').'-\d+$/') as $name) {
            $n = substr($name, \strlen($family) + 1);
            if ($n !== $base) {
                $pairs[\sprintf('%s %s − %s %s', $label, $n, $label, $base)] = [$name, $family.'-'.$base];
            }
        }

        return $pairs;
    }

    /**
     * Every <take>-raw against <take>.
     *
     * @return array<string, array{string, string}>
     */
    public static function raw(HallTakes $takes): array
    {
        $pairs = [];
        foreach ($takes->named('/-raw$/') as $name) {
            $show = substr($name, 0, -\strlen('-raw'));
            if (isset($takes->takes[$show])) {
                $pairs[$show.' raw − show'] = [$name, $show];
            }
        }

        return $pairs;
    }

    public function claims(string $name): bool
    {
        return false;
    }

    public function build(HallTakes $takes): array
    {
        $section = Sections::section(
            $this->id,
            $this->title,
            trim($this->about.' One line per pair: the first take minus the second'.(null === $this->range ? '' : \sprintf(', with the zoom of %s to %s below', HallCharts::hz($this->range[0]), HallCharts::hz($this->range[1]))).'.'.(null === $takes->hires ? '' : ' Lines subtract the variable-smoothed Welch transfers from the WAVs and fade below γ² 0.5. Dots subtract the original third-octave transfer bands where available. Source: tools/hall/hires.py.')),
            \sprintf('Both takes measured with --reference=6 on the same spot and mics, so their difference cancels the room and the mics. Bands below γ² %.1f in either take are left out of the mean.%s', HallTakes::COHERENT, null === $takes->hires ? '' : ' Welch uses the reference loopback directly and needs no peak from the original lag search.'),
        );
        $pairs = ($this->pairs)($takes);
        if ([] === $pairs) {
            return [...$section, 'note' => 'No such pairs in these directories.'];
        }
        $series = $legend = $results = [];
        $i = 0;
        foreach ($pairs as $label => [$a, $b]) {
            $color = HallCharts::color($i++);
            $legend[] = Sections::key($color, $label);
            $means = [];
            foreach (HallTakes::MICS as $input => $mic) {
                $original = HallCharts::difference($takes->transfer($a, $input)['bands'] ?? [], $takes->transfer($b, $input)['bands'] ?? []);
                $hires = HallCharts::difference($takes->hires?->bands($a, $input) ?? [], $takes->hires?->bands($b, $input) ?? [], precision: 3);
                $series[$input][] = [
                    'curve' => [] === $hires ? $original : $hires,
                    'dots' => [] === $hires ? [] : $original,
                    'color' => $color,
                    'coherentOnly' => [] === $hires,
                ];
                $means[$mic] = HallCharts::coherentMean([] === $hires ? $original : $hires);
            }
            $results[] = $label.' '.HallCharts::perMic($means);
        }
        $names = array_values(array_unique(array_merge(...array_values($pairs))));
        $panels = [];
        foreach ($takes->spots($names) as $input => $mic) {
            $panels[] = ['title' => $mic, 'svg' => HallCharts::curveChart($series[$input], coherentOnly: true, zero: true, range: $this->range)];
        }

        return [
            ...$section,
            'result' => 'Mean difference over the coherent bands: '.implode('; ', $results).'.',
            'panels' => $panels,
            'legend' => [...$legend, Sections::key(SessionCharts::MARK.SessionCharts::FADED, 'γ² below 0.5'.(null === $this->range ? '' : ', or outside the evaluated range'))],
            'list' => $takes->logFor($names),
            'takes' => $names,
        ];
    }
}
