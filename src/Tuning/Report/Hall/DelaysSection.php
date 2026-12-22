<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;
use Maantje\Charts\Annotations\XAxis\XAxisLineAnnotation;
use Maantje\Charts\Annotations\YAxis\YAxisLineAnnotation;
use Maantje\Charts\Chart;
use Maantje\Charts\Line\Line;
use Maantje\Charts\Line\Point;

/**
 * The delays of one hall day from HallDelays (tools/hall/delays.py): the 8x8 settings before and after as a table,
 * then per chart one panel with its own legend and one line on how to read it.
 *
 * Panels: the sub arrivals per mic before and after (40–160 Hz impulse responses), the sub pair's sum loss over the
 * SKRAM delay with the candidates I, N and H, the measured sub pair levels per candidate, the sub and tops envelopes
 * (100–350 Hz) before and after the tops delay, the sub/top sum loss over the tops delay, and the stack levels
 * before and after. Every curve comes computed from the JSON; the section only draws it and reads a few values off
 * it. It claims no take: the sets it uses keep their own sections.
 */
final class DelaysSection implements HallSection
{
    /** Colours by role, the same role in the same colour in every panel */
    private const PICK = HallCharts::SERIES[0];
    private const N = HallCharts::SERIES[1];
    private const H = HallCharts::SERIES[2];
    private const SKRAM = HallCharts::SERIES[0];
    private const FLEXY = HallCharts::SERIES[1];
    private const SUBS = HallCharts::SERIES[0];
    private const TOPS_BEFORE = HallCharts::SERIES[3];
    private const TOPS_AFTER = HallCharts::SERIES[4];
    private const GATE_20 = HallCharts::SERIES[0];
    private const GATE_30 = HallCharts::SERIES[2];
    private const FULL = HallCharts::SERIES[1];
    private const BEFORE = HallCharts::SERIES[1];
    private const AFTER = HallCharts::SERIES[0];
    private const BEFORE_GATED = HallCharts::SERIES[3];
    private const AFTER_GATED = HallCharts::SERIES[2];

    /** Panel ids, for links from the overview page */
    public const PAIR_LOSS = 'delays-pair-loss';
    public const TOP_LOSS = 'delays-top-loss';

    public function __construct(private readonly ?HallDelays $delays)
    {
    }

    public function claims(string $name): bool
    {
        return false;
    }

    public function build(HallTakes $takes): array
    {
        $section = Sections::section(
            'delays',
            'Delays',
            'The delays and polarities set on 18.12., and why: when each box arrives at each mic, how much of the sum is lost over each delay, and the levels before and after. Each chart has its own legend and reading; time and delay in ms, 48 samples = 1 ms.',
            'tools/hall/delays.py computes everything from the take sets of 18.12. (3 × 20 s each, inputs 1–3 the mics, input 6 the reference loopback of OUT7): per mic the transfer H = Gxy / Gxx against input 6 (Welch, 65536-sample segments), averaged as complex values over the repeats, γ² the smallest of any repeat. Impulse responses are the inverse FFT of H, so 0 ms is OUT7 leaving the 8x8; band-passed zero-phase (|H| of a 4th-order Butterworth), so a peak stays where it is. Sum loss of two parts a and b: 20 log10((|a| + |b|) / |a + b|), 0 dB where they add in phase, averaged over the band, the sub pair weighted by γ² where both parts reach 0.9, the sub/top pair by 1/f. Gate: 1 ms fade-in ending 3 ms before the tops\' peak, flat, half-Hann fade over the last third; the hall\'s first wall reflections come 17–21 ms after the direct sound. "Computed" curves shift or invert a measured part by the setting; "measured" curves are takes in that state. Levels are calibrated (M2 and M3 minus files/calibration/match-r1-in2.txt and -in3.txt). Regenerate: python3 -I tools/hall/delays.py files/measurements/2026-12-16-egitlweg-6-hall, then sdwa5-dsp:session-report tests/fixtures/hall-2026-12-16 --show-base=files/presets/2026-12-18-hall-tuned; the scripts behind the numbers are in tools/hall/README.md.',
        );
        if (null === $this->delays) {
            return [...$section, 'note' => 'No delays-*.json in these directories; tools/hall/delays.py writes it.'];
        }
        $d = $this->delays;
        $mics = $d->mics();
        $names = array_column($mics, 'name');
        $pair = array_map($d->pairLoss(...), array_combine($names, $names));
        $top = $d->topLoss('mean');
        $mark = static fn (array $loss, string $key): ?array => array_values(array_filter($loss['marks'], static fn (array $m): bool => $m['key'] === $key))[0] ?? null;

        $panels = [
            ...array_map(fn (array $mic): array => $this->subArrivals($d, $mic), $mics),
            $this->pairLossPanel($pair),
            $this->pairLevels($d, $names, $takes->hires),
            $this->topArrivals($d, $mics),
            $this->topLossPanel($d, [...$names, 'mean']),
            $this->stackLevels($d, $names, $takes->hires),
        ];

        return [
            ...$section,
            'result' => \sprintf(
                'Set: SKRAM (OUT3) +110 samples and Flexy (OUT4) inverted, candidate I; tops (OUT5/OUT6) +384 samples (8.0 ms). Sub pair loss 40–160 Hz at %s: %s dB before, %s dB with I. Sub/top loss 100–350 Hz, 20 ms gate, mean of the mics: %s dB at tops 0 ms, %s dB at 8.0 ms.',
                $d->spots(),
                implode('/', array_map(static fn (array $l): string => self::fixed($mark($l, 'now')['loss_db'] ?? null), $pair)),
                implode('/', array_map(static fn (array $l): string => self::fixed($mark($l, 'I')['loss_db'] ?? null), $pair)),
                self::fixed($top['marks']['20 ms']['0.0'] ?? null),
                self::fixed($top['marks']['20 ms']['8.0'] ?? null),
            ),
            'table' => $this->settingsTable($d),
            'panels' => $panels,
            'list' => $this->numbers($d, $names, $pair),
        ];
    }

    /**
     * The settings before and after, one row per output.
     *
     * @return array{head: list<string>, rows: list<list<string>>}
     */
    private function settingsTable(HallDelays $d): array
    {
        $ms = static fn (int $samples): string => \sprintf('%d samples (%.2f ms)', $samples, $samples / $d->rate() * 1000);
        $rows = [];
        foreach ($d->settings() as $s) {
            $rows[] = [
                $s['output'],
                $s['box'],
                $s['delay_before'] === $s['delay_after'] ? $ms($s['delay_before']).', unchanged' : $ms($s['delay_before']).' → '.$ms($s['delay_after']),
                $s['polarity_before'] === $s['polarity_after'] ? $s['polarity_before'].', unchanged' : $s['polarity_before'].' → '.$s['polarity_after'],
                $s['change'],
                $s['filters'],
            ];
        }

        return ['head' => ['Output', 'Box', 'Delay', 'Polarity', 'Change', 'Filters (unchanged)'], 'rows' => $rows];
    }

    /**
     * @param array{name: string, input: int, spot: string} $mic
     *
     * @return array{title: string, svg: string, read: string, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function subArrivals(HallDelays $d, array $mic): array
    {
        $curves = $d->arrivals('subs', $mic['name']);
        $plot = static fn (string $state, string $title): Chart => SessionCharts::linearPlot(
            [
                ...self::line($curves['pair_'.$state], SessionCharts::MARK, SessionCharts::THIN),
                ...self::line($curves['flexy_'.$state], self::FLEXY),
                ...self::line($curves['skram_'.$state], self::SKRAM),
            ],
            'ms after OUT7 (reference) leaves the 8x8',
            0.0,
            60.0,
            10.0,
            $title,
            min: -1.0,
            max: 1.0,
            yAnnotations: [self::zero()],
        );

        return [
            'title' => HallDelays::title($mic).': sub arrivals, 40–160 Hz',
            'svg' => SessionCharts::stack($plot('before', 'before'), $plot('after', 'after')),
            'read' => 'Upper: before (SKRAM 192 samples, Flexy normal; each box measured alone, the pair measured as set). Lower: after (SKRAM 302 samples, Flexy inverted; SKRAM and Flexy computed from the before takes, +110 samples and × −1, the pair measured as set). Where the blue and orange swings line up, the boxes add; one scale per mic, largest swing = 1.',
            'legend' => [
                Sections::key(self::SKRAM, 'SKRAM (OUT3)'),
                Sections::key(self::FLEXY, 'Flexy (OUT4)'),
                Sections::key(SessionCharts::MARK, 'pair measured'),
            ],
        ];
    }

    /**
     * @param array<string, array{curves: array<string, list<array{float, float}>>, best: array<string, array{delay_ms: float, loss_db: float}>, marks: list<array{key: string, curve: string, delay_samples: int, delay_ms: float, loss_db: float}>}> $pair
     *
     * @return array{id: string, title: string, svg: string, read: string, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function pairLossPanel(array $pair): array
    {
        $colors = ['inverted' => self::PICK, 'normal' => self::N, 'highpass' => self::H];
        $charts = [];
        foreach ($pair as $mic => $loss) {
            $lines = [];
            foreach ($colors as $curve => $color) {
                array_push($lines, ...self::line($loss['curves'][$curve], $color));
            }
            $marks = [];
            foreach ($loss['marks'] as $m) {
                $color = 'now' === $m['key'] ? SessionCharts::MARK : $colors[$m['curve']];
                $lines[] = new Line([new Point($m['delay_ms'], $m['loss_db'], $color, SessionCharts::DOT + 1)], size: 0);
                $marks[] = self::mark($m['delay_ms'], $m['key']);
            }
            $charts[] = SessionCharts::linearPlot($lines, 'extra SKRAM delay against before, ms', -15.0, 15.0, 5.0, $mic.' dB', $marks, min: 0.0);
        }

        return [
            'id' => self::PAIR_LOSS,
            'title' => 'Sub pair: sum loss over the SKRAM delay, 40–160 Hz',
            'svg' => SessionCharts::stack(...$charts),
            'read' => 'Computed from SKRAM and Flexy measured alone (before): the loss if SKRAM were delayed by x ms more, per polarity. Lower is better. Dots: now (0 ms, normal), I (+110 samples, inverted, set), N (−106 samples, normal), H (−72 samples with Flexy\'s 35.1 Hz high-pass on SKRAM).',
            'legend' => [
                Sections::key(self::PICK, 'polarity inverted between SKRAM and Flexy (I)'),
                Sections::key(self::N, 'SKRAM normal (now, N)'),
                Sections::key(self::H, 'SKRAM normal with high-pass 35.1 Hz (H)'),
                Sections::key(SessionCharts::MARK, 'setting, dot at its loss', 'dash'),
            ],
        ];
    }

    /**
     * @param list<string> $names
     *
     * @return array{title: string, svg: string, read: string, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function pairLevels(HallDelays $d, array $names, ?HallHires $hires): array
    {
        $colors = ['now' => SessionCharts::MARK, 'N' => self::N, 'H' => self::H, 'I' => self::PICK];
        $charts = $gains = [];
        $sets = ['now' => 'subs-both-wiz', 'I' => 'subs-cand-i', 'N' => 'subs-cand-n', 'H' => 'subs-cand-h'];
        foreach ($names as $index => $mic) {
            $levels = $d->levels('pair', $mic);
            $gains[] = self::fixed(self::at($levels['I'], 40.0) - self::at($levels['now'], 40.0), 1);
            $lines = [];
            foreach ($colors as $key => $color) {
                $curve = HallCharts::transferCurve($hires?->bands($sets[$key], $d->mics()[$index]['input']) ?? []);
                array_push($lines, ...HallCharts::withDots([] === $curve ? $levels[$key] : $curve, $color, [] === $curve ? [] : $levels[$key]));
            }
            $charts[] = SessionCharts::frequencyPlot($lines, $mic.' dB', height: SessionCharts::SMALL_HEIGHT, fromHz: 25.0, toHz: 200.0);
        }

        return [
            'title' => 'Sub pair: levels per candidate, measured',
            'svg' => SessionCharts::stack(...$charts),
            'read' => \sprintf('Each line is a take set of the pair in that state (subs-both-wiz, subs-cand-i, -n, -h), third octaves 31.5–160 Hz, calibrated; faded where γ² is below 0.5. At 40 Hz I is %s dB above now at %s.', implode('/', $gains), $d->spots()),
            'legend' => [
                Sections::key(SessionCharts::MARK, 'now (before)'),
                Sections::key(self::PICK, 'I: Flexy inverted, SKRAM 302 samples (set)'),
                Sections::key(self::N, 'N: SKRAM 86 samples'),
                Sections::key(self::H, 'H: SKRAM high-pass 35.1 Hz, 120 samples'),
                Sections::key(SessionCharts::MARK.SessionCharts::FADED, 'γ² below 0.5'),
            ],
        ];
    }

    /**
     * @param list<array{name: string, input: int, spot: string}> $mics
     *
     * @return array{title: string, svg: string, read: string, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function topArrivals(HallDelays $d, array $mics): array
    {
        $charts = [];
        $onsets = [];
        foreach ($mics as $mic) {
            $curves = $d->arrivals('tops', $mic['name']);
            $charts[] = SessionCharts::linearPlot(
                [
                    ...self::line($curves['stack_after'], SessionCharts::MARK, SessionCharts::THIN),
                    ...self::line($curves['tops_before'], self::TOPS_BEFORE),
                    ...self::line($curves['tops_after'], self::TOPS_AFTER),
                    ...self::line($curves['subs'], self::SUBS),
                ],
                'ms after OUT7 (reference) leaves the 8x8',
                0.0,
                60.0,
                10.0,
                $mic['name'],
                min: 0.0,
                max: 1.0,
            );
            $onsets[] = \sprintf('%s subs %s, tops %s → %s ms', $mic['name'], ...array_map(static fn (string $k): string => \sprintf('%.1f', self::onset($curves[$k])), ['subs', 'tops_before', 'tops_after']));
        }

        return [
            'title' => 'Subs and tops: arrivals at the crossover, envelopes 100–350 Hz',
            'svg' => SessionCharts::stack(...$charts),
            'read' => \sprintf('Envelope of each part\'s impulse response in the crossover band: the subs (state I, measured), the tops at 0 ms (measured) and at 8.0 ms (computed, +384 samples), and the stack as set (measured). Arrival, the first rise above half of a curve\'s maximum: %s. One scale per mic.', implode('; ', $onsets)),
            'legend' => [
                Sections::key(self::SUBS, 'subs, state I'),
                Sections::key(self::TOPS_BEFORE, 'tops before, 0 ms'),
                Sections::key(self::TOPS_AFTER, 'tops after, 8.0 ms'),
                Sections::key(SessionCharts::MARK, 'stack measured after'),
            ],
        ];
    }

    /**
     * @param list<string> $names the mics and 'mean'
     *
     * @return array{id: string, title: string, svg: string, read: string, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function topLossPanel(HallDelays $d, array $names): array
    {
        $colors = ['full' => self::FULL, '30 ms' => self::GATE_30, '20 ms' => self::GATE_20];
        $charts = [];
        foreach ($names as $mic) {
            $loss = $d->topLoss($mic);
            $lines = [];
            foreach ($colors as $view => $color) {
                array_push($lines, ...self::line($loss['curves'][$view], $color));
                foreach ($loss['marks'][$view] as $delay => $value) {
                    $lines[] = new Line([new Point((float) $delay, $value, $color, SessionCharts::DOT + 1)], size: 0);
                }
            }
            $charts[] = SessionCharts::linearPlot($lines, 'tops delay, ms (tops polarity normal)', -10.0, 20.0, 5.0, ('mean' === $mic ? 'mean' : $mic).' dB', [self::mark(0.0, 'before'), self::mark(8.0, 'set 8.0 ms')], min: 0.0);
        }
        $mean = $d->topLoss('mean');

        return [
            'id' => self::TOP_LOSS,
            'title' => 'Subs and tops: sum loss over the tops delay, 100–350 Hz',
            'svg' => SessionCharts::stack(...$charts),
            'read' => \sprintf(
                'Computed from the subs (state I) and the tops measured alone: the loss if the tops were delayed by x ms. The gated lines hold the direct sound only, the full line the hall as well. Best of the mean over the mics: 20 ms gate %s ms, 30 ms gate %s ms, full %s ms; each mic\'s own minima are listed under Method. Dots: the loss at 0 and 8.0 ms.',
                Sections::signed($mean['best']['20 ms']['delay_ms'], 2),
                Sections::signed($mean['best']['30 ms']['delay_ms'], 2),
                Sections::signed($mean['best']['full']['delay_ms'], 2),
            ),
            'legend' => [
                Sections::key(self::GATE_20, '20 ms gate'),
                Sections::key(self::GATE_30, '30 ms gate'),
                Sections::key(self::FULL, 'full response'),
                Sections::key(SessionCharts::MARK, 'before (0 ms) and set (8.0 ms)', 'dash'),
            ],
        ];
    }

    /**
     * @param list<string> $names
     *
     * @return array{title: string, svg: string, read: string, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function stackLevels(HallDelays $d, array $names, ?HallHires $hires): array
    {
        $colors = ['before_full' => self::BEFORE, 'before_gated' => self::BEFORE_GATED, 'after_full' => self::AFTER, 'after_gated' => self::AFTER_GATED];
        $charts = [];
        foreach ($names as $index => $mic) {
            $levels = $d->levels('stack', $mic);
            $lines = [];
            foreach ($colors as $key => $color) {
                $curve = 'after_full' === $key ? HallCharts::transferCurve($hires?->bands('stack-wiz-aligned', $d->mics()[$index]['input']) ?? []) : [];
                array_push($lines, ...HallCharts::withDots([] === $curve ? $levels[$key] : $curve, $color, [] === $curve ? [] : $levels[$key]));
            }
            $charts[] = SessionCharts::frequencyPlot($lines, $mic.' dB', height: SessionCharts::SMALL_HEIGHT, fromHz: 80.0, toHz: 800.0);
        }

        return [
            'title' => 'Stack: levels before and after the tops delay',
            'svg' => SessionCharts::stack(...$charts),
            'read' => 'Third octaves 100–630 Hz, calibrated. Before: subs (state I) + tops at 0 ms, computed from the measured parts. After: the stack measured as set (stack-wiz-aligned). Full response and 20 ms gate (direct sound; 1 / 20 ms = 50 Hz, so below ca. 200 Hz the gated line is smoother than a third octave). Faded where the measured stack\'s γ² is below 0.5.'.(null === $hires ? '' : ' Only the measured full response is smoothed from the WAV transfer; its dots are the third octaves.'),
            'legend' => [
                Sections::key(self::BEFORE, 'before, full (computed)'),
                Sections::key(self::BEFORE_GATED, 'before, 20 ms gate (computed)'),
                Sections::key(self::AFTER, 'after, full (measured)'),
                Sections::key(self::AFTER_GATED, 'after, 20 ms gate (measured)'),
                Sections::key(SessionCharts::MARK.SessionCharts::FADED, 'γ² below 0.5'),
            ],
        ];
    }

    /**
     * The best delays and marked losses as text, the table view of the loss charts.
     *
     * @param list<string>                                                                                                                                                                                                                             $names
     * @param array<string, array{curves: array<string, list<array{float, float}>>, best: array<string, array{delay_ms: float, loss_db: float}>, marks: list<array{key: string, curve: string, delay_samples: int, delay_ms: float, loss_db: float}>}> $pair
     *
     * @return list<string>
     */
    private function numbers(HallDelays $d, array $names, array $pair): array
    {
        $list = [];
        foreach ($pair as $mic => $loss) {
            $list[] = \sprintf(
                'Sub pair %s: best SKRAM extra delay normal %s ms (%s dB), inverted %s ms (%s dB), with high-pass %s ms (%s dB); %s.',
                $mic,
                Sections::signed($loss['best']['normal']['delay_ms'], 2),
                self::fixed($loss['best']['normal']['loss_db']),
                Sections::signed($loss['best']['inverted']['delay_ms'], 2),
                self::fixed($loss['best']['inverted']['loss_db']),
                Sections::signed($loss['best']['highpass']['delay_ms'], 2),
                self::fixed($loss['best']['highpass']['loss_db']),
                implode(', ', array_map(static fn (array $m): string => \sprintf('%s at %s samples %s dB', $m['key'], Sections::signed($m['delay_samples'], 0), self::fixed($m['loss_db'])), $loss['marks'])),
            );
        }
        foreach ([...$names, 'mean'] as $mic) {
            $loss = $d->topLoss($mic);
            $list[] = \sprintf(
                'Sub/top %s: %s.',
                $mic,
                implode('; ', array_map(static fn (string $view): string => \sprintf(
                    '%s best %s ms (%s dB), at 0 ms %s dB, at 8.0 ms %s dB',
                    $view,
                    Sections::signed($loss['best'][$view]['delay_ms'], 2),
                    self::fixed($loss['best'][$view]['loss_db']),
                    self::fixed($loss['marks'][$view]['0.0'] ?? null),
                    self::fixed($loss['marks'][$view]['8.0'] ?? null),
                ), HallDelays::TOP_VIEWS)),
            );
        }

        return $list;
    }

    /**
     * One curve as a line.
     *
     * @param list<array{float, float}> $points
     *
     * @return list<Line>
     */
    private static function line(array $points, string $color, int $size = SessionCharts::THICK): array
    {
        return [] === $points ? [] : [new Line($points, size: $size, color: $color)];
    }

    /**
     * A dashed vertical mark with its label at the foot of the plot.
     */
    private static function mark(float $x, string $label): XAxisLineAnnotation
    {
        return new XAxisLineAnnotation(x: $x, color: SessionCharts::MARK, size: 1, fontSize: 11, dash: '4 4', label: $label, labelColor: 'currentColor', labelBackgroundColor: 'none', labelOffsetX: 2);
    }

    private static function zero(): YAxisLineAnnotation
    {
        return new YAxisLineAnnotation(y: 0.0, color: SessionCharts::MARK, size: 1, dash: '6 3', labelBackgroundColor: 'none');
    }

    /**
     * The x where a curve first reaches half of its maximum: the arrival of an envelope, which its largest value
     * is not when a reflection comes in louder than the direct sound.
     *
     * @param list<array{float, float}> $points
     */
    public static function onset(array $points): float
    {
        $max = max([0.0, ...array_column($points, 1)]);
        foreach ($points as [$x, $y]) {
            if ($y >= $max / 2) {
                return $x;
            }
        }

        return $points[0][0] ?? 0.0;
    }

    /**
     * The dB of the band nearest to $hz in a third-octave curve.
     *
     * @param list<array{float, float, bool}> $curve [Hz, dB, coherent]
     */
    public static function at(array $curve, float $hz): float
    {
        $best = $curve[0] ?? [$hz, 0.0, false];
        foreach ($curve as $band) {
            if (abs(log($band[0] / $hz)) < abs(log($best[0] / $hz))) {
                $best = $band;
            }
        }

        return $best[1];
    }

    /**
     * A dB value with $decimals decimals and a real minus sign, or "–".
     */
    private static function fixed(?float $value, int $decimals = 2): string
    {
        return null === $value ? '–' : str_replace('-', '−', \sprintf('%.*f', $decimals, $value));
    }
}
