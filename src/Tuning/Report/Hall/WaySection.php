<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;

/**
 * The Tecnares side by side for one way (horn way, low way or both), per mic, each against the first box.
 */
final class WaySection implements HallSection
{
    /** tec-<n>, optionally -nohorn, then -hf, -lf or nothing for the full take */
    public const TAKES = '/^tec-(\d+)(-nohorn)?(?:-(hf|lf))?$/';

    private const WAYS = ['hf' => 'horn way', 'lf' => 'low way', '' => 'full take'];

    /**
     * @param string $way hf, lf or '' for the full take
     */
    public function __construct(private readonly string $way)
    {
        if (!isset(self::WAYS[$way])) {
            throw new \InvalidArgumentException(\sprintf('Unknown way "%s".', $way));
        }
    }

    public function claims(string $name): bool
    {
        return false;
    }

    public function build(HallTakes $takes): array
    {
        $label = self::WAYS[$this->way];
        $section = Sections::section(
            'tecnare-'.('' === $this->way ? 'full' : $this->way),
            'Tecnares compared: '.$label,
            \sprintf('One panel per mic, one line per Tecnare: the %s against the reference loopback (upper chart), the zoom of the crossover region %s to %s, and its coherence (lower chart), same spot, same trim. Bold where γ² reaches 0.5; a Tecnare with repeats draws their mean with a ±1 SD band.', $label, HallCharts::hz(HallCharts::TOP_CROSSOVER[0]), HallCharts::hz(HallCharts::TOP_CROSSOVER[1])),
            \sprintf('Takes tec-<n>%s of each box, or their repeats -r1 … -rN averaged per band, measure with --reference=6 as in the box sections. The result is each box minus the first box, averaged over the third-octave bands where both are coherent (γ² %.1f); the list names the band of the largest difference.', '' === $this->way ? '' : '-'.$this->way, HallTakes::COHERENT),
        );
        $boxes = $members = [];
        foreach ($takes->sets(self::TAKES) as $set => $names) {
            if (1 === preg_match(self::TAKES, $set, $m) && ($m[3] ?? '') === $this->way) {
                $boxes[$set] = 'Tecnare '.$m[1].('' === ($m[2] ?? '') ? '' : ' (no horns)');
                $members[$set] = $names;
            }
        }
        if (\count($boxes) < 2) {
            return [...$section, 'note' => 'Fewer than two Tecnares with this way in these directories.'];
        }
        $names = array_keys($boxes);
        $first = $names[0];
        $series = $diffs = $list = [];
        foreach (HallTakes::MICS as $input => $mic) {
            $firstBands = $takes->setTransfer($members[$first], $input);
            foreach ($names as $i => $name) {
                $bands = $takes->setTransfer($members[$name], $input);
                $series[$input][] = [
                    'curve' => HallCharts::transferCurve($bands),
                    'coherence' => HallCharts::coherenceCurve($bands),
                    'color' => HallCharts::color($i),
                    'band' => HallCharts::sdBand($bands),
                ];
                if ($name !== $first) {
                    $curve = HallCharts::difference($bands, $firstBands);
                    $diffs[$name][$mic] = HallCharts::coherentMean($curve);
                    $coherent = array_values(array_filter($curve, static fn (array $p): bool => $p[2]));
                    usort($coherent, static fn (array $a, array $b): int => abs($b[1]) <=> abs($a[1]));
                    if ([] !== $coherent) {
                        $list[] = \sprintf('%s minus %s at %s: largest %s dB at %s.', $boxes[$name], $boxes[$first], $mic, HallCharts::db($coherent[0][1]), HallCharts::hz($coherent[0][0]));
                    }
                }
            }
        }
        $panels = [];
        foreach (HallTakes::MICS as $input => $mic) {
            $panels[] = ['title' => $mic, 'svg' => HallCharts::transferPanel($series[$input], HallCharts::TOP_CROSSOVER)];
        }
        $result = 'Against '.$boxes[$first].', mean over the coherent bands: '.implode('; ', array_map(
            static fn (string $name, array $byMic): string => $boxes[$name].' '.HallCharts::perMic($byMic),
            array_keys($diffs),
            $diffs,
        )).'.';
        $legend = array_map(static fn (string $box, int $i): array => Sections::key(HallCharts::color($i), $box), array_values($boxes), array_keys($names));

        return [
            ...$section,
            'result' => $result,
            'panels' => $panels,
            'legend' => [...$legend, Sections::key(SessionCharts::MARK.SessionCharts::FADED, 'γ² below 0.5')],
            'list' => $list,
            'takes' => array_merge(...array_values($members)),
        ];
    }
}
