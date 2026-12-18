<?php

namespace App\Tuning\Report\Hall;

use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;
use Maantje\Charts\Line\Line;

/**
 * Parameter checks of the show base: per parameter one chart per mic with the measured variant sets, the show
 * value first, the computed sweep thin and grey behind them, and a table of the figures of tools/hall/param_checks.py.
 *
 * The curves come at 1/24 octave and get the variable smoothing of the hall charts (HallHires::smooth()); the sets
 * have no third-octave fixture, so no dots. It claims no take: the sets of the checks are not in the take directory.
 */
final class ParamChecksSection implements HallSection
{
    public const ID = 'param-checks';

    /** The computed sweep, behind the measured lines */
    public const COMPUTED = '#cfcfcf';

    /**
     * The parameters in page order: panel title, the measured or highlighted lines by label pattern in slot order
     * (the show value first), the computed sweep by label pattern, and the labels whose figures go into the table.
     *
     * @var array<string, array{title: string, lines: list<array{match: string, legend: string}>, computed: string, sweep: string, table: string}>
     */
    public const PARAMETERS = [
        'tops-eq' => [
            'title' => 'Tops cut at 396.9 Hz, Q 0.90 (stack)',
            'lines' => [
                ['match' => '/^measured -6 dB/', 'legend' => 'show −6 dB, measured (stack-now)'],
                ['match' => '/^measured -8 dB/', 'legend' => '−8 dB, stack computed from the measured tops-eq8'],
                ['match' => '/^measured -4 dB/', 'legend' => '−4 dB, stack computed from the measured tops-eq4'],
            ],
            'computed' => '/^computed /',
            'sweep' => 'computed −10 … 0 dB in 1 dB steps',
            'table' => '/^measured /',
        ],
        'flexy-hpf' => [
            'title' => 'Flexy high-pass, LR24 (sub pair)',
            'lines' => [
                ['match' => '/^measured 35\.1 Hz/', 'legend' => 'show 35.1 Hz, measured (subs-now)'],
                ['match' => '/^measured 29\.8 Hz/', 'legend' => '29.8 Hz, measured (subs-hpf30)'],
                ['match' => '/^measured 40\.3 Hz/', 'legend' => '40.3 Hz, measured (subs-hpf40)'],
            ],
            'computed' => '/^computed /',
            'sweep' => 'computed 26.0 … 45.2 Hz, every 8x8 grid step',
            'table' => '/^measured /',
        ],
        'crossover' => [
            'title' => 'Sub/top split (stack)',
            'lines' => [
                ['match' => '/^measured stack 185 Hz/', 'legend' => 'show 185 Hz, measured (stack-now)'],
                ['match' => '/^measured stack 151 Hz/', 'legend' => '151 Hz, measured (stack-xo150)'],
                ['match' => '/^measured stack 228 Hz/', 'legend' => '228 Hz, measured (stack-xo228), reference only, above Flexy\'s 200 Hz'],
            ],
            'computed' => '/^computed split /',
            'sweep' => 'computed split 150.4 … 185.1 Hz, each at its best tops delay',
            'table' => '/^computed (185|151|228) Hz|^computed split (150\.4|185\.1) Hz/',
        ],
        'sub-split' => [
            'title' => 'SKRAM and Flexy overlapping against separated (sub pair)',
            'lines' => [
                ['match' => '/^measured overlapping/', 'legend' => 'show: overlapping, measured (subs-now)'],
                ['match' => '/^computed split 49\.6 Hz/', 'legend' => 'separated at 49.6 Hz, computed'],
                ['match' => '/^computed split 80\.6 Hz/', 'legend' => 'separated at 80.6 Hz, computed'],
            ],
            'computed' => '/^computed split /',
            'sweep' => 'computed separations 49.6 … 99.2 Hz, each at its best SKRAM delay',
            'table' => '/^measured |^computed split (49\.6|80\.6) Hz/',
        ],
        'skram-tuning' => [
            'title' => 'SKRAM vents: 4 open against 2 open (SKRAM alone and the sub pair)',
            'lines' => [
                ['match' => '/^measured SKRAM open/', 'legend' => 'show: SKRAM alone, 4 vents open, 29.5 Hz (skram-now)'],
                ['match' => '/^measured SKRAM blocked/', 'legend' => 'SKRAM alone, 2 vents open, 20.5 Hz (skram-blocked)'],
                ['match' => '/^measured pair open/', 'legend' => 'show: pair, 4 vents open (subs-now)'],
                ['match' => '/^measured pair blocked/', 'legend' => 'pair, 2 vents open (subs-blocked)'],
            ],
            'computed' => '/^computed pair blocked/',
            'sweep' => 'pair computed from skram-blocked and flexy-now at the re-optimised SKRAM delay',
            'table' => '/^blocked minus open|^computed pair blocked/',
        ],
    ];

    /** Figure names of the file that the table writes out */
    private const FIGURES = ['low_mid_db' => 'low-mid balance 315–630 Hz minus 1–4 kHz dB'];

    /** The measured variants and the computed label they verify, by parameter */
    private const PAIRS = [
        'tops-eq' => ['/^measured -8 dB/' => 'computed -8 dB', '/^measured -4 dB/' => 'computed -4 dB'],
        'flexy-hpf' => ['/^measured 29\.8 Hz/' => 'computed 29.8 Hz', '/^measured 40\.3 Hz/' => 'computed 40.3 Hz'],
    ];

    public function __construct(private readonly HallParamChecks $checks, private readonly ?HallDelays $delays = null)
    {
    }

    public function claims(string $name): bool
    {
        return false;
    }

    public function build(HallTakes $takes): array
    {
        $mics = StackPartsSection::mics($this->delays);
        $gaps = $this->gaps();
        $section = Sections::section(
            self::ID,
            'Parameter checks',
            \sprintf(
                'Five parameters of the show base %s, each measured at its show value and at one or two variants, with the computed sweep behind them. %sThe repeats of each set agree within 0.27 dB (hall log 18.12., 65536-sample segments). Lines use variable fractional-octave smoothing: 1/24 octave through 100 Hz, 1/6 at 1 kHz and 1/3 at 10 kHz and above; no dots, as the sets have no third-octave fixture. Mics: %s.',
                StackPartsSection::SHOW_BASE,
                null === $gaps ? '' : \sprintf('Computed equals measured within %s–%s dB in the figures of every measured variant. ', self::number($gaps[0], 2), self::number($gaps[1], 2)),
                implode('; ', array_map(static fn (array $m): string => '' === $m['spot'] ? $m['name'] : $m['name'].' '.$m['spot'], $mics)),
            ),
            'tools/hall/param_checks.py writes param-checks-<date>.json beside the takes: per parameter and mic the measured sets and the computed sweep at 1/24 octave, calibrated with the match-r1 files, with the figures of the tables. A filter on one output is linear, so a variant is the measured part times the ratio of the new filter to the old one; the measured variants verify the computation. The sets of 18.12. evening, 3 × 20 s each against input 6. The script\'s docstring defines every figure.',
        );
        $panels = [];
        $measured = $computed = 0;
        foreach (self::PARAMETERS as $parameter => $config) {
            $labels = $this->checks->labels($parameter);
            if ([] === $labels) {
                continue;
            }
            $drawn = $this->drawn($labels, $config);
            $sweep = array_values(array_filter($labels, static fn (string $l): bool => 1 === preg_match($config['computed'], $l) && !\in_array($l, array_column($drawn, 'label'), true)));
            $measured += \count(array_filter($drawn, static fn (array $d): bool => str_starts_with($d['label'], 'measured')));
            $computed += \count($sweep) + \count(array_filter($drawn, static fn (array $d): bool => str_starts_with($d['label'], 'computed')));
            $charts = [];
            foreach (array_keys($mics) as $input) {
                $charts[] = $this->chart($parameter, 'M'.$input, $drawn, $sweep, $mics[$input]['name'].' dB');
            }
            $panels[] = [
                'id' => 'param-'.$parameter,
                'title' => \sprintf('%d. %s', \count($panels) + 1, $config['title']),
                'svg' => SessionCharts::stack(...$charts),
                'read' => $this->read($parameter),
                'legend' => [
                    ...array_map(static fn (array $d): array => Sections::key($d['color'], $d['legend']), $drawn),
                    Sections::key(self::COMPUTED, $config['sweep']),
                ],
                'table' => $this->table($parameter, array_values(array_filter($labels, static fn (string $l): bool => 1 === preg_match($config['table'], $l))), array_keys($mics)),
            ];
        }
        if ([] === $panels) {
            return [...$section, 'note' => 'The parameter checks file holds none of the parameters this section draws.'];
        }

        return [
            ...$section,
            'about' => 'Tops cut, Flexy high-pass, sub/top split, SKRAM/Flexy overlap and SKRAM vents: measured variants beside the computed sweep.',
            'result' => \sprintf('%d parameters at %d mics: %d measured curves and %d computed per mic.', \count($panels), \count($mics), $measured, $computed),
            'panels' => $panels,
        ];
    }

    /**
     * The lines a parameter draws in slot order, each with its label in the file and its colour.
     *
     * @param list<string>                                                                                                            $labels
     * @param array{lines: list<array{match: string, legend: string}>, computed: string, sweep: string, table: string, title: string} $config
     *
     * @return list<array{label: string, legend: string, color: string}>
     */
    private function drawn(array $labels, array $config): array
    {
        $drawn = [];
        foreach ($config['lines'] as $slot => $line) {
            $label = array_values(array_filter($labels, static fn (string $l): bool => 1 === preg_match($line['match'], $l)))[0] ?? null;
            if (null !== $label) {
                $drawn[] = ['label' => $label, 'legend' => $line['legend'], 'color' => HallCharts::color($slot)];
            }
        }

        return $drawn;
    }

    /**
     * One mic's chart: the sweep thin and grey behind, the drawn lines thick on top, the show value last.
     *
     * @param list<array{label: string, legend: string, color: string}> $drawn
     * @param list<string>                                              $sweep
     */
    private function chart(string $parameter, string $mic, array $drawn, array $sweep, string $unit): \Maantje\Charts\Chart
    {
        $lines = [];
        $from = \INF;
        $to = 0.0;
        $add = function (string $label, int $size, string $color) use ($parameter, $mic, &$lines, &$from, &$to): void {
            $curve = $this->checks->curve($parameter, $mic, $label);
            if ([] === $curve) {
                return;
            }
            $hz = array_column($curve, 0);
            $smoothed = HallHires::smooth($hz, array_column($curve, 1));
            $lines[] = new Line(array_map(static fn (float $f, float $db): array => [log10($f), $db], $hz, $smoothed), size: $size, color: $color);
            $from = min($from, $hz[0]);
            $to = max($to, $hz[\count($hz) - 1]);
        };
        foreach ($sweep as $label) {
            $add($label, SessionCharts::THIN, self::COMPUTED);
        }
        foreach (array_reverse($drawn) as $line) {
            $add($line['label'], SessionCharts::THICK, $line['color']);
        }
        if ([] === $lines) {
            return SessionCharts::frequencyPlot([], $unit, height: SessionCharts::SMALL_HEIGHT);
        }

        return SessionCharts::frequencyPlot($lines, $unit, height: SessionCharts::SMALL_HEIGHT, fromHz: $from, toHz: $to);
    }

    /**
     * The figures of the labels, one row per label and figure, one column per mic.
     *
     * @param list<string> $labels
     * @param list<int>    $inputs
     *
     * @return array{head: list<string>, rows: list<list<string>>}
     */
    private function table(string $parameter, array $labels, array $inputs): array
    {
        $rows = [];
        foreach ($labels as $label) {
            $figures = $this->checks->figures($parameter, 'M'.$inputs[0], $label);
            foreach (array_keys($figures) as $key) {
                $row = [self::text($label), self::text(self::FIGURES[$key] ?? $key)];
                foreach ($inputs as $input) {
                    $value = $this->checks->figures($parameter, 'M'.$input, $label)[$key] ?? null;
                    $row[] = null === $value ? '–' : self::number($value, 2);
                }
                $rows[] = $row;
            }
        }

        return ['head' => ['Variant', 'Figure', ...array_map(static fn (int $i): string => 'M'.$i, $inputs)], 'rows' => $rows];
    }

    /**
     * The reading of one parameter: the owner's decision of 18.12. and the figures that carry it, read from the file.
     */
    private function read(string $parameter): string
    {
        return match ($parameter) {
            'tops-eq' => \sprintf(
                'Low-mid balance of the stack, mean 315–630 Hz minus mean 1–4 kHz, at the show −6 dB: %s; without the cut (computed 0 dB): %s. −6 dB fits a house tilt of −1 dB/octave, which wants ca. −7 dB; a flat target would want −11 to −12 dB. The −4 and −8 dB stacks are stack-now − tops-now + the measured tops variant.',
                $this->perMic('tops-eq', '/^measured -6 dB/', 'low_mid_db'),
                $this->perMic('tops-eq', '/^computed 0 dB$/', 'low_mid_db'),
            ),
            'flexy-hpf' => \sprintf(
                'Owner decision 18.12.: the Flexy high-pass stays at 35.1 Hz. 29.8 Hz adds %s at 39.4 Hz and lies below the driver\'s 35 Hz rating; 40.3 Hz costs %s there.',
                $this->delta('flexy-hpf', '/^measured 29\.8 Hz/', '/^measured 35\.1 Hz/', '39.4 Hz'),
                $this->delta('flexy-hpf', '/^measured 40\.3 Hz/', '/^measured 35\.1 Hz/', '39.4 Hz'),
            ),
            'crossover' => $this->readCrossover(),
            'sub-split' => $this->readSubSplit(),
            'skram-tuning' => $this->readVents(),
            default => '',
        };
    }

    private function readCrossover(): string
    {
        $means = [];
        foreach ($this->checks->labels('crossover') as $label) {
            $mean = $this->checks->figures('crossover', 'M1', $label)['mean loss best dB'] ?? null;
            if (null !== $mean && str_starts_with($label, 'computed split ')) {
                $means[] = $mean;
            }
        }
        $show = $this->first('crossover', '/^computed 185 Hz/');
        $now = $best = [];
        foreach (['M1', 'M2', 'M3'] as $mic) {
            $figures = null === $show ? [] : $this->checks->figures('crossover', $mic, $show);
            if (isset($figures['loss now dB'], $figures['loss best dB'])) {
                $now[] = $figures['loss now dB'];
                $best[] = $figures['loss best dB'];
            }
        }
        $delay = null === $show ? null : ($this->checks->figures('crossover', 'M1', $show)['tops delay ms'] ?? null);

        return trim(\sprintf(
            'Owner decision 18.12.: the split stays at 185 Hz. %s %s The measured stacks are the sum of their measured subs and tops sets within %s dB (stack gap).',
            [] === $means ? '' : \sprintf('Every computed split from 150.4 to 185.1 Hz has a mean sum loss of %s–%s dB at its best tops delay, so the split moves the sum by at most %s dB.', self::number(min($means), 2), self::number(max($means), 2), self::number(max($means) - min($means), 2)),
            [] === $now || null === $delay ? '' : \sprintf('The show tops delay of 8.00 ms holds: the best delay in its cycle, %s ms, lowers the mean sum loss over the mics by only %s dB.', self::number($delay, 2), self::number(array_sum($now) / \count($now) - array_sum($best) / \count($best), 2)),
            self::number($this->largest('crossover', '/^computed (185|151|228) Hz/', 'stack gap dB') ?? 0.0, 2),
        ));
    }

    private function readSubSplit(): string
    {
        $levels = [];
        foreach ($this->checks->labels('sub-split') as $label) {
            foreach (['M1', 'M2', 'M3'] as $mic) {
                $level = $this->checks->figures('sub-split', $mic, $label)['level vs overlap 31.5-125 dB'] ?? null;
                if (null !== $level) {
                    $levels[] = -$level;
                }
            }
        }

        return [] === $levels
            ? 'Owner decision 18.12.: SKRAM and Flexy stay overlapping.'
            : \sprintf('Owner decision 18.12.: SKRAM and Flexy stay overlapping. Every computed separation plays %s–%s dB quieter from 31.5 to 125 Hz than the overlapping pair.', self::number(min($levels), 1), self::number(max($levels), 1));
    }

    private function readVents(): string
    {
        $label = $this->first('skram-tuning', '/^blocked minus open, SKRAM/');
        $parts = [];
        foreach (['20 Hz', '25 Hz', '31.5 Hz', '160 Hz'] as $band) {
            $values = [];
            foreach (['M1', 'M2', 'M3'] as $mic) {
                $value = null === $label ? null : ($this->checks->figures('skram-tuning', $mic, $label)[$band] ?? null);
                if (null !== $value) {
                    $values[] = $value;
                }
            }
            if ([] !== $values) {
                $parts[] = \sprintf('%s to %s dB at %s', HallCharts::db(min($values)), HallCharts::db(max($values)), $band);
            }
        }

        return 'Owner decision 18.12.: the SKRAM vents stay open for the event.'.([] === $parts ? '' : ' SKRAM alone with 2 vents open against 4: '.implode(', ', $parts).' over the three mics.').' The grey pair is computed from skram-blocked and flexy-now at the SKRAM delay with the lowest mean loss.';
    }

    /**
     * Per mic the value of a figure of the first label matching a pattern: "M1 +2.5, M2 +1.9, M3 +3.3 dB".
     */
    private function perMic(string $parameter, string $pattern, string $figure): string
    {
        $label = $this->first($parameter, $pattern);
        $parts = [];
        foreach (['M1', 'M2', 'M3'] as $mic) {
            $value = null === $label ? null : ($this->checks->figures($parameter, $mic, $label)[$figure] ?? null);
            $parts[] = $mic.' '.HallCharts::db($value);
        }

        return implode(', ', $parts).' dB';
    }

    /**
     * A figure of one label minus that of another, per mic: "+0.9, +0.9 and +1.2 dB (M1–M3)".
     */
    private function delta(string $parameter, string $pattern, string $basePattern, string $figure): string
    {
        $label = $this->first($parameter, $pattern);
        $base = $this->first($parameter, $basePattern);
        $values = [];
        foreach (['M1', 'M2', 'M3'] as $mic) {
            $a = null === $label ? null : ($this->checks->figures($parameter, $mic, $label)[$figure] ?? null);
            $b = null === $base ? null : ($this->checks->figures($parameter, $mic, $base)[$figure] ?? null);
            $values[] = HallCharts::db(null === $a || null === $b ? null : $a - $b);
        }

        return \sprintf('%s and %s dB (M1–M3)', implode(', ', \array_slice($values, 0, -1)), end($values));
    }

    /**
     * The smallest and the largest figure gap of a measured variant against its computed twin, the crossover's stack
     * gap included; null without any pair in the file.
     *
     * @return array{float, float}|null
     */
    private function gaps(): ?array
    {
        $gaps = [];
        foreach (self::PAIRS as $parameter => $pairs) {
            foreach ($pairs as $pattern => $computed) {
                $label = $this->first($parameter, $pattern);
                if (null === $label) {
                    continue;
                }
                $gap = null;
                foreach (['M1', 'M2', 'M3'] as $mic) {
                    $twin = $this->checks->figures($parameter, $mic, $computed);
                    foreach ($this->checks->figures($parameter, $mic, $label) as $key => $value) {
                        if (isset($twin[$key])) {
                            $gap = max($gap ?? 0.0, abs($value - $twin[$key]));
                        }
                    }
                }
                if (null !== $gap) {
                    $gaps[] = $gap;
                }
            }
        }
        foreach ($this->checks->labels('crossover') as $label) {
            if (1 === preg_match('/^computed (185|151|228) Hz/', $label)) {
                $gap = $this->largest('crossover', '/^'.preg_quote($label, '/').'$/', 'stack gap dB');
                if (null !== $gap) {
                    $gaps[] = $gap;
                }
            }
        }

        return [] === $gaps ? null : [min($gaps), max($gaps)];
    }

    /**
     * The largest value of a figure over the mics and the labels matching a pattern.
     */
    private function largest(string $parameter, string $pattern, string $figure): ?float
    {
        $values = [];
        foreach ($this->checks->labels($parameter) as $label) {
            if (1 !== preg_match($pattern, $label)) {
                continue;
            }
            foreach (['M1', 'M2', 'M3'] as $mic) {
                $value = $this->checks->figures($parameter, $mic, $label)[$figure] ?? null;
                if (null !== $value) {
                    $values[] = $value;
                }
            }
        }

        return [] === $values ? null : max($values);
    }

    private function first(string $parameter, string $pattern): ?string
    {
        return array_values(array_filter($this->checks->labels($parameter), static fn (string $l): bool => 1 === preg_match($pattern, $l)))[0] ?? null;
    }

    /**
     * A label or figure name as the page writes it: a real minus before a number, an en dash between two numbers.
     */
    private static function text(string $text): string
    {
        return preg_replace(['/(?<=^|[\s(])-(?=\d)/', '/(?<=\d)-(?=\d)/'], ['−', '–'], $text) ?? $text;
    }

    private static function number(float $value, int $decimals): string
    {
        return str_replace('-', '−', \sprintf('%.*f', $decimals, 0.0 === round($value, $decimals) ? 0.0 : $value));
    }
}
