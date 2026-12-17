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
            \sprintf('One panel per mic, one line per Tecnare: the %s against the reference loopback (upper chart) and its coherence (lower chart), same spot, same trim. Bold where γ² reaches 0.5.', $label),
            \sprintf('Takes tec-<n>%s of each box, measure with --reference=6 as in the box sections. The result is each box minus the first box, averaged over the third-octave bands where both are coherent (γ² %.1f); the list names the band of the largest difference.', '' === $this->way ? '' : '-'.$this->way, HallTakes::COHERENT),
        );
        $boxes = [];
        foreach ($takes->named(self::TAKES) as $name) {
            if (1 === preg_match(self::TAKES, $name, $m) && ($m[3] ?? '') === $this->way) {
                $boxes[$name] = 'Tecnare '.$m[1].('' === ($m[2] ?? '') ? '' : ' (no horns)');
            }
        }
        if (\count($boxes) < 2) {
            return [...$section, 'note' => 'Fewer than two Tecnares with this way in these directories.'];
        }
        $names = array_keys($boxes);
        $first = $names[0];
        $series = $diffs = $list = [];
        foreach (HallTakes::MICS as $input => $mic) {
            foreach ($names as $i => $name) {
                $bands = $takes->transfer($name, $input)['bands'] ?? [];
                $series[$input][] = [
                    'curve' => HallCharts::transferCurve($bands),
                    'coherence' => HallCharts::coherenceCurve($bands),
                    'color' => HallCharts::color($i),
                ];
                if ($name !== $first) {
                    $curve = HallCharts::difference($bands, $takes->transfer($first, $input)['bands'] ?? []);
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
            $panels[] = ['title' => $mic, 'svg' => HallCharts::transferPanel($series[$input])];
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
            'takes' => $names,
        ];
    }
}
