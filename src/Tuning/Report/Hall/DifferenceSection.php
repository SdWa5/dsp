<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;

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
            trim($this->about.' One panel per mic, one line per pair: the first take minus the second, drawn only in the third-octave bands where both are coherent'.(null === $this->range ? '' : \sprintf(', with the zoom of %s to %s below', HallCharts::hz($this->range[0]), HallCharts::hz($this->range[1]))).'.'),
            \sprintf('Both takes measured with --reference=6 on the same spot and mics, so their difference cancels the room and the mics. Bands below γ² %.1f in either take are left out; the result averages the drawn bands.', HallTakes::COHERENT),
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
                $curve = HallCharts::difference($takes->transfer($a, $input)['bands'] ?? [], $takes->transfer($b, $input)['bands'] ?? []);
                $series[$input][] = ['curve' => $curve, 'color' => $color];
                $means[$mic] = HallCharts::coherentMean($curve);
            }
            $results[] = $label.' '.HallCharts::perMic($means);
        }
        $panels = [];
        foreach (HallTakes::MICS as $input => $mic) {
            $panels[] = ['title' => $mic, 'svg' => HallCharts::curveChart($series[$input], coherentOnly: true, zero: true, range: $this->range)];
        }
        $names = array_values(array_unique(array_merge(...array_values($pairs))));

        return [
            ...$section,
            'result' => 'Mean difference over the coherent bands: '.implode('; ', $results).'.',
            'panels' => $panels,
            'legend' => $legend,
            'list' => $takes->logFor($names),
            'takes' => $names,
        ];
    }
}
