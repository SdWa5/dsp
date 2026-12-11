<?php

namespace App\Tuning;

use App\Filter\Chain;
use App\Filter\Complex;
use App\Filter\Crossover;
use App\Measurement\Excitation;
use App\Measurement\Response;
use App\Protocol\Scale;
use Maantje\Charts\Annotations\XAxis\XAxisLineAnnotation;
use Maantje\Charts\Chart;
use Maantje\Charts\Grid;
use Maantje\Charts\Line\Line;
use Maantje\Charts\Line\Lines;
use Maantje\Charts\Line\Point;
use Maantje\Charts\XAxis;
use Maantje\Charts\YAxis;

/**
 * Charts for the home sessions, from the take fixtures and verification cases of one or more directories.
 *
 * Each section is a chart as SVG with a caption naming its pass mark, or null with a note when its takes are
 * missing, and a legend of its marks (kind line, faded, dash, dot or range) that the page draws above the chart. The
 * numbers stay in docs/measurements.md; this only draws them. Frequency axes are log10(Hz), because
 * the chart library has no log axis.
 */
final class SessionReport
{
    public const FROM_HZ = 1000.0;
    public const TO_HZ = 8000.0;
    /** Frequency axis of every plot; outside FROM_HZ to TO_HZ the lines fade, since the pass marks skip it */
    public const PLOT_FROM_HZ = 20.0;
    public const PLOT_TO_HZ = 20000.0;
    /** The mic-channels gate reads the bands from 1 to 4 kHz */
    public const GATE_TO_HZ = 4000.0;
    /** Takes of two crossover ways whose shots 0 and 1 go to Align: session A's c1-xo-*, session B's align runs */
    public const ALIGN_TAKES = '/^c1-xo-|-align-(?!verify-)/';
    /** Pass limits of A2 (dB per third-octave band and samples of delay) and A3 (dB), as in HomeBoseTest */
    private const A2_LIMIT = 0.5;
    private const A3_LIMIT = 1.0;
    /** Fewest runs of a take group that get an align band; with two, t = 12.7 makes it wider than the chart */
    private const MIN_BAND_RUNS = 3;

    private const NOTEBOOK_HEADSET = ['notebook-headset-1', 'notebook-headset-2', 'notebook-headset-3'];
    private const NOTEBOOK_INTERNAL = ['notebook-internal-1', 'notebook-internal-2', 'notebook-internal-3'];

    /**
     * The speaker and mic matrix of 2026-12-10: per mic, per speaker set, the takes averaged into one line.
     */
    private const MATRIX = [
        'Headset mic' => [
            'Bose' => ['bose-headset-1', 'bose-headset-2', 'bose-headset-3'],
            'Notebook' => self::NOTEBOOK_HEADSET,
            'All' => ['all-headset-1', 'all-headset-2', 'all-headset-3'],
        ],
        'Built-in mic' => [
            'Bose' => ['bose-internal-1', 'bose-internal-2', 'bose-internal-3'],
            'Notebook' => self::NOTEBOOK_INTERNAL,
            'All' => ['all-internal-1', 'all-internal-2', 'all-internal-3'],
        ],
    ];

    /**
     * The crossover and alignment takes of 2026-12-10: LK −24 at 2 kHz, low on Out1, high on Out2.
     */
    private const CROSSOVER = [
        'xo' => ['xo-1', 'xo-2', 'xo-3'],
        'flip' => ['xo-flip-1', 'xo-flip-2', 'xo-flip-3'],
        'fixed-flip' => ['xo-fixed-flip-1', 'xo-fixed-flip-2', 'xo-fixed-flip-3'],
        'delay' => ['xo-delay-1', 'xo-delay-2', 'xo-delay-3'],
        'fixed-delay' => ['xo-fixed-delay-1', 'xo-fixed-delay-2', 'xo-fixed-delay-3'],
    ];

    /** @var array<string, array<string, mixed>> raw take JSON by name, in directory and name order */
    private array $takes = [];

    /** @var array<string, array<string, mixed>> context JSON by take name, see TakeContext */
    private array $contexts = [];

    /** @var list<array{case: string, plant: string, alignPath: string, verifyPath: string}> */
    private array $cases = [];
    private ?float $geometryOffset = null;
    /** @var array<string, float|null> tape-measure offset by take name prefix, from geometry-<prefix>.json */
    private array $offsets = [];
    /** @var array<string, array{bands: list<array{hz: float, coherence: float}>, points: list<array{hz: float, coherence: float}>, segments: int}>|null */
    private ?array $micChannels = null;

    /**
     * @param list<string> $dirs fixture directories with take JSON, geometry.json and mic-channels.json; a
     *                           geometry-<prefix>.json holds the rig of the takes named <prefix>-*, such as
     *                           geometry-p2.json for a second mic position. An optional cases/cases.json
     *                           indexes verification cases and their takes separately from arrival plots.
     */
    public function __construct(array $dirs)
    {
        foreach ($dirs as $dir) {
            $dir = rtrim($dir, '/');
            $found = 0;
            foreach (glob($dir.'/*.json') ?: [] as $path) {
                $name = basename($path, '.json');
                $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
                if (str_ends_with($path, TakeContext::SUFFIX)) {
                    $this->contexts[basename($path, TakeContext::SUFFIX)] = $data;
                } elseif ('geometry' === $name) {
                    $this->geometryOffset ??= self::offset(RigGeometry::fromFile($path));
                } elseif (str_starts_with($name, 'geometry-')) {
                    $this->offsets[substr($name, \strlen('geometry-'))] ??= self::offset(RigGeometry::fromFile($path));
                } elseif ('mic-channels' === $name) {
                    $this->micChannels ??= $data;
                } elseif (\is_array($data) && isset($data['shots'])) {
                    $this->takes[$name] = $data;
                    ++$found;
                }
            }
            if (0 === $found) {
                throw new \InvalidArgumentException(\sprintf('No take JSON in %s', $dir));
            }

            $caseDir = $dir.'/cases';
            $manifest = $caseDir.'/cases.json';
            if (is_file($manifest)) {
                foreach (json_decode((string) file_get_contents($manifest), true, flags: \JSON_THROW_ON_ERROR) as $case) {
                    $this->cases[] = [
                        'case' => $case['case'],
                        'plant' => $case['plant'],
                        'alignPath' => $caseDir.'/'.$case['align'].'.json',
                        'verifyPath' => $caseDir.'/'.$case['verify'].'.json',
                    ];
                }
            }
        }
    }

    /**
     * @return list<array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>}>
     */
    public function sections(): array
    {
        return [
            $this->repeatability(),
            $this->cut(),
            $this->arrivals(),
            $this->twoWay(),
            $this->align(),
            $this->verify(),
            $this->micChannels(),
            $this->notebookSpeakers(),
            $this->speakerMicMatrix(),
            $this->crossover(),
            SessionNoise::section($this->takes),
            SessionContext::section($this->contexts),
        ];
    }

    /**
     * One sentence on what the takes played and how they were analysed, read from the take JSON.
     *
     * Rig laptop plays periodic pink noise from Excitation::pinkPeriod, rig device the 8x8's pink test tone. The
     * most common level stands alone; every other level names its takes.
     */
    public function setup(): string
    {
        $sources = $levels = $periods = $rates = $seeds = $sizes = [];
        foreach ($this->takes as $name => $take) {
            $rate = (int) ($take['rate'] ?? 0);
            $rates[$rate] = true;
            $periods[(int) ($take['periods'] ?? 0)] = true;
            $levels[self::number((float) ($take['level'] ?? 0.0))][] = $name;
            if ('laptop' === ($take['rig'] ?? null)) {
                $sources['laptop'] = $rate;
                $seeds[(int) ($take['seed'] ?? 1)] = true;
                $sizes[(int) ($take['period'] ?? Excitation::PERIOD)] = true;
            } else {
                $sources['device'] = $rate;
            }
        }

        $played = [];
        if (isset($sources['laptop'])) {
            $played[] = \sprintf(
                'periodic pink noise (%s-sample period, %s s, seed%s %s)',
                implode(', ', array_keys($sizes)),
                implode(', ', array_map(static fn (int $size): string => \sprintf('%.2f', $size / max(1, $sources['laptop'])), array_keys($sizes))),
                1 === \count($seeds) ? '' : 's',
                implode(', ', array_keys($seeds)),
            );
        }
        if (isset($sources['device'])) {
            $played[] = "the 8x8's pink test tone";
        }

        uasort($levels, static fn (array $a, array $b): int => \count($b) <=> \count($a));
        $parts = [];
        foreach ($levels as $level => $names) {
            $dbfs = str_replace('-', '−', (string) $level).' dBFS';
            $parts[] = [] === $parts ? 'at '.$dbfs.' RMS' : implode(', ', $names).' at '.$dbfs;
        }

        $count = implode(' or ', array_keys($periods));
        $khz = implode(' or ', array_map(static fn (int $rate): string => self::number($rate / 1000), array_keys($rates)));

        return \sprintf(
            'Every take played %s %s; %s %s analysed per shot at %s kHz.',
            implode(' or ', $played),
            implode(', ', $parts),
            $count,
            '1' === $count ? 'period' : 'periods',
            $khz,
        );
    }

    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function repeatability(): array
    {
        $names = $this->named('/^a2-full-\d+$/');
        $section = self::section(
            'repeatability',
            'A2 repeatability',
            'The line is the mean of the takes, the band their scatter (±1 SD band): a thin band means the takes repeat. Faded parts lie outside 1 to 8 kHz and are no evidence.',
            '1/12-octave smoothed |H| of both ways over the five full takes; band = mean ± s, s the sample standard deviation (n − 1). The headset mic is deaf below ca. 200 Hz. Zoom chart below: the evaluated range, linked by dashed zoom lines. Pass: in every third-octave band from 1 to 8 kHz the min–max range of the takes is at most 0.5 dB, and the delay of Out2 − Out1 at most 0.5 samples.',
        );
        if ([] === $names) {
            return [...$section, 'note' => 'No a2-full-* takes in these directories.'];
        }
        $svg = $this->meanBandChart($names);

        return [...$section, 'result' => $this->repeatabilityResult($names), 'svg' => $svg, 'legend' => [
            self::key(SessionCharts::OUT1, 'Out1 (low way), mean in dB of the takes'),
            self::key(SessionCharts::OUT1, 'Out1 ±1 SD band of the takes', 'range'),
            self::key(SessionCharts::OUT2, 'Out2 (high way), mean in dB of the takes'),
            self::key(SessionCharts::OUT2, 'Out2 ±1 SD band of the takes', 'range'),
            self::key(SessionCharts::OUT1.SessionCharts::FADED, 'outside the evaluated range', 'faded'),
            self::key(SessionCharts::MARK, 'evaluated range 1 to 8 kHz', 'dash'),
        ]];
    }

    /**
     * Measured minus predicted as in HomeBoseTest::testA3CutMatchesThePrediction.
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function cut(): array
    {
        $section = self::section(
            'cut',
            'A3 planted cut',
            'Blue is the measured change, black the predicted one; a pass keeps the measured line inside the grey acceptance band. Faded parts lie outside 1 to 8 kHz.',
            'Change of Out1 between take a2-full-1 and take a3-cut, which adds a −6 dB PEQ at 2520 Hz: measured, 1/12-octave smoothed, against what Chain::output predicts. The blue band around the measured line is the ± √2 · s band, with s the sample standard deviation of the five full takes of A2, because the change is the difference of two takes; the grey band is the acceptance band, the prediction ± 1 dB. Zoom chart below: the evaluated range 1 to 8 kHz. Pass: every third-octave band from 1 to 8 kHz inside the acceptance band.',
        );
        if (!isset($this->takes['a3-cut'], $this->takes['a2-full-1'])) {
            return [...$section, 'note' => 'Needs the takes a3-cut and a2-full-1.'];
        }
        $cutTake = $this->takes['a3-cut'];
        $baseTake = $this->takes['a2-full-1'];
        $predictedCut = Chain::output($cutTake['settings']['out1']);
        $predictedBase = Chain::output($baseTake['settings']['out1']);
        $cutPoints = self::smoothed($cutTake['shots'][0], from: self::PLOT_FROM_HZ, to: self::PLOT_TO_HZ);
        $basePoints = self::smoothed($baseTake['shots'][0], from: self::PLOT_FROM_HZ, to: self::PLOT_TO_HZ);
        $measured = $predicted = $tolerance = [];
        if (array_column($cutPoints, 0) === array_column($basePoints, 0)) {
            foreach ($cutPoints as $i => [$x, $db]) {
                $measured[] = [$x, $db - $basePoints[$i][1]];
            }
        } else {
            $base = array_column(self::bands($baseTake['shots'][0]), 'db', 'label');
            foreach (self::bands($cutTake['shots'][0]) as $band) {
                $measured[] = [log10($band['hz']), $band['db'] - $base[$band['label']]];
            }
        }
        foreach ($measured as [$x]) {
            $hz = 10 ** $x;
            $change = $predictedCut->db($hz) - $predictedBase->db($hz);
            $predicted[] = [$x, $change];
            if ($hz >= self::FROM_HZ * 0.99 && $hz <= self::TO_HZ * 1.01) {
                $tolerance[] = [$x, $change - 1.0, $change + 1.0];
            }
        }

        $bands = [new Band($tolerance, SessionCharts::MARK.SessionCharts::BAND_FILL_FADED, SessionCharts::MARK)];
        $repeats = $this->perTake($this->named('/^a2-full-\d+$/'), 0);
        if (\count($repeats) > 1 && array_column($repeats[0], 0) === array_column($measured, 0)) {
            $noise = [];
            foreach (Statistics::deviation($repeats) as $i => [$x, $low, , $mean]) {
                // a3-cut minus a2-full-1: the difference of two takes that each scatter by s scatters by √2 · s
                $sd = M_SQRT2 * ($mean - $low);
                $noise[] = [$x, $measured[$i][1] - $sd, $measured[$i][1] + $sd];
            }
            array_push($bands, ...SessionCharts::fadedBand($noise, SessionCharts::OUT1, self::FROM_HZ, self::TO_HZ));
        }
        $peak = new XAxisLineAnnotation(x: log10(2520.0), color: SessionCharts::MARK, size: 1, dash: '4 4', labelBackgroundColor: 'none');
        $upper = SessionCharts::frequencyPlot([
            new Line($predicted, size: SessionCharts::THIN, color: 'currentColor'),
            new Line($measured, size: SessionCharts::THICK, color: SessionCharts::OUT1),
        ], 'dB', [
            ...SessionCharts::rangeMarks(self::FROM_HZ, self::TO_HZ),
            $peak,
        ], bands: $bands);

        return [...$section, 'result' => self::cutResult($baseTake, $cutTake), 'svg' => SessionCharts::zoomChart($upper, [
            new Line(SessionCharts::split($predicted, self::FROM_HZ, self::TO_HZ)[1], size: SessionCharts::THIN, color: 'currentColor'),
            new Line(SessionCharts::split($measured, self::FROM_HZ, self::TO_HZ)[1], size: SessionCharts::THIN, color: SessionCharts::OUT1),
        ], $bands, [$peak]), 'legend' => [
            self::key(SessionCharts::OUT1, 'measured change'),
            self::key(SessionCharts::OUT1, '± √2 · s band, s the sample standard deviation of the A2 takes', 'range'),
            self::key(SessionCharts::OUT1.SessionCharts::FADED, 'measured, outside the evaluated range', 'faded'),
            self::key('currentColor', 'predicted change'),
            self::key(SessionCharts::MARK, 'acceptance band, prediction ± 1 dB', 'range'),
            self::key(SessionCharts::MARK, 'evaluated range 1 to 8 kHz and the planted 2520 Hz', 'dash'),
        ]];
    }

    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function arrivals(): array
    {
        $measured = null !== $this->geometryOffset || [] !== array_filter($this->offsets, 'is_float');
        $section = self::section('arrivals', 'Arrivals', 'One dot per take; 0 means the sound arrives when the tape measure says. Upper chart: first sound, lower chart: loudest moment.', \sprintf(
            'Each take plays Out1 alone, then Out2 alone, and times when the sound of each box reaches the mic. A dot is how much later Out2 arrived than Out1, minus what the tape measure predicts for the take\'s mic position (%s). The time is read two ways, one chart each: the first sound of the box (upper chart, what align uses since 1.6.0) and its loudest moment (lower chart), which for Out1 is a wall reflection ca. 7 ms after its direct sound. 48 samples are 1 ms. One row per take group; the dots of a row are nudged up or down only so they do not hide each other, and the bar under them spans their mean ± s, s the sample standard deviation, its end ticks meeting when s is 0. Crossover takes (c1-xo) add the delay of the 2520 Hz filters. p1-align-* stood at R1 and p2-align-* at R2 of session B run 2 (Rig geometry); a2-full, a3-cut and c1-xo are session A.',
            $measured ? $this->predictions() : 'no geometry reading yet, so 0',
        ));
        $rows = $missing = $groups = [];
        foreach ($this->takes as $name => $take) {
            // Only takes with nothing planted; a planted delay such as c3-xo-d12's would read as an arrival
            if (!self::twoWays($take) || (!preg_match(self::ALIGN_TAKES, $name) && !preg_match('/^[a-z]\d*-full-\d+$/', $name))) {
                continue;
            }
            [$a, $b] = [$take['shots'][0]['transfer'], $take['shots'][1]['transfer']];
            if (!isset($a['onset'], $b['onset'])) {
                $missing[] = $name;
                continue;
            }
            $group = self::group($name);
            $reference = $this->offsets[(string) strstr($name, '-', true)] ?? $this->geometryOffset ?? 0.0;
            $onset = $b['onset'] - $a['onset'] - $reference;
            $groups[$group]['first sound'][] = $onset;
            $row = \sprintf('%s: first sound %s', $name, self::signed($onset, 0));
            if (isset($a['delay'], $b['delay'])) {
                $peak = $b['delay'] - $a['delay'] - $reference;
                $groups[$group]['loudest'][] = $peak;
                $row .= \sprintf(', loudest %s', self::signed($peak, 0));
            }
            $rows[] = $row;
        }
        if ([] === $rows) {
            return [...$section, 'note' => 'No take with an onset on both ways.'];
        }
        $svg = $stats = [];
        foreach (['first sound' => SessionCharts::OUT1, 'loudest' => SessionCharts::OUT2] as $measure => $color) {
            $byGroup = array_filter(array_map(static fn (array $g): array => $g[$measure] ?? [], $groups));
            $svg[] = self::stripChart($measure, $byGroup, $color);
        }
        foreach (['first sound' => 'First sound, mean ± s from the tape-measure prediction: ', 'loudest' => 'Loudest moment: '] as $measure => $lead) {
            $parts = [];
            foreach ($groups as $group => $byMeasure) {
                if (!isset($byMeasure[$measure])) {
                    continue;
                }
                [$mean, $sigma] = Statistics::meanAndSigma($byMeasure[$measure]);
                $count = \count($byMeasure[$measure]);
                $parts[] = \sprintf('%s %s ± %.1f%s (%d %s)', $group, self::signed($mean), $sigma, [] === $parts ? ' samples' : '', $count, 1 === $count ? 'take' : 'takes');
            }
            if ([] !== $parts) {
                $stats[] = $lead.implode(', ', $parts).'.';
            }
        }
        if ([] !== $missing) {
            $stats[] = 'No clear arrival: '.implode(', ', $missing).'.';
        }

        return [
            ...$section,
            'result' => implode(' ', $stats),
            'svg' => implode('', $svg),
            'list' => $rows,
            'legend' => [
                self::key(SessionCharts::OUT1, 'first sound of a box (onset), one dot per take', 'dot'),
                self::key(SessionCharts::OUT2, 'loudest moment (peak), one dot per take', 'dot'),
                self::key(SessionCharts::MARK, 'mean ± s of the take group, under its dots'),
                self::key(SessionCharts::MARK, $measured ? 'tape-measure prediction' : 'zero', 'dash'),
            ],
        ];
    }

    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function twoWay(): array
    {
        $section = self::section(
            'two-way',
            'Fake 2-way',
            'The filters used in the align tests: Out1 low-pass and Out2 high-pass. The ways overlap near 2520 Hz, where their relative delay and polarity determine how they sum. The thick lines are the filters as measured, the thin ones theory.',
            'LK-24 at frequency index 210, computed with App\\Filter\\Crossover at 48 kHz. The sum adds the complex responses before converting to dB. Measured filter = mean crossover take (c1-xo) minus mean full-range take (a2-full), same rig, 1/12 octave; band ± √(s_xo² + s_full²), the scatter of one take pair. The measured sum is the c1-xo shot with both outputs minus the complex mean of the a2-full Out1 and Out2 shots (one full-range box); combining separate shots holds because their timing repeats within 0.5 samples (A2). The headset mic is deaf below ca. 200 Hz.',
        );
        $corner = Scale::indexToHz(210);
        $lowPass = new Crossover(10, $corner, high: false);
        $highPass = new Crossover(10, $corner, high: true);
        $low = $high = $sum = [];
        $deviation = 0.0;
        $steps = (int) ceil(48 * log(self::PLOT_TO_HZ / self::PLOT_FROM_HZ, 2));
        for ($step = 0; $step <= $steps; ++$step) {
            $hz = min(self::PLOT_TO_HZ, self::PLOT_FROM_HZ * 2 ** ($step / 48));
            $x = log10($hz);
            [$lr, $li] = $lowPass->at($hz);
            [$hr, $hi] = $highPass->at($hz);
            $low[] = [$x, Complex::db([$lr, $li])];
            $high[] = [$x, Complex::db([$hr, $hi])];
            $sumDb = Complex::db([$lr + $hr, $li + $hi]);
            $sum[] = [$x, $sumDb];
            $deviation = max($deviation, abs($sumDb));
        }
        $deviation = max(0.01, ceil(100 * $deviation) / 100);
        $cornerMark = new XAxisLineAnnotation(x: log10($corner), color: SessionCharts::MARK, size: 1, dash: '4 4', labelBackgroundColor: 'none');
        $result = \sprintf('Each way −%.1f dB at %.0f Hz. The sum stays within ±%.2f dB of 0 dB from 20 Hz to 20 kHz.', abs($lowPass->db($corner)), $corner, $deviation);
        $theory = [
            new Line($low, size: SessionCharts::THIN, color: SessionCharts::OUT1),
            new Line($high, size: SessionCharts::THIN, color: SessionCharts::OUT2),
            new Line($sum, size: SessionCharts::THIN, color: SessionCharts::MARK),
        ];
        $legend = [
            self::key(SessionCharts::OUT1, 'Out1 low-pass, theory'),
            self::key(SessionCharts::OUT2, 'Out2 high-pass, theory'),
            self::key(SessionCharts::MARK, 'Sum, theory'),
        ];

        $measured = $this->measuredFilters();
        if (\is_string($measured)) {
            return [...$section,
                'result' => $result,
                'note' => $measured,
                'svg' => SessionCharts::frequencyPlot($theory, 'dB', [$cornerMark], min: -40.0, max: 6.0)->render(),
                'legend' => $legend,
            ];
        }

        $lines = $bands = $atCorner = [];
        foreach ([SessionCharts::OUT1, SessionCharts::OUT2, SessionCharts::MARK] as $k => $color) {
            [$mean, $band] = $measured[$k];
            array_push($bands, ...SessionCharts::fadedBand($band, $color, self::FROM_HZ, self::TO_HZ));
            $lines[] = new Line($mean, size: SessionCharts::THICK, color: $color);
            $atCorner[] = self::signed(self::at($mean, log10($corner)));
        }
        $result .= \sprintf(' Measured c1-xo minus a2-full at %.0f Hz: Out1 %s dB, Out2 %s dB, sum %s dB (theory −6.0, −6.0, 0.0).', $corner, ...$atCorner);
        $annotations = [$cornerMark, ...SessionCharts::rangeMarks(self::FROM_HZ, self::TO_HZ)];
        $upper = SessionCharts::frequencyPlot([...$lines, ...$theory], 'dB', $annotations, min: -40.0, max: 6.0, bands: $bands);

        return [...$section,
            'read' => $section['read'].' Zoom chart below: the evaluated range.',
            'result' => $result,
            'svg' => SessionCharts::zoomChart($upper, [...$lines, ...$theory], $bands, [$cornerMark], 'dB', self::FROM_HZ, self::TO_HZ),
            'legend' => [
                self::key(SessionCharts::OUT1, 'Out1 measured'),
                self::key(SessionCharts::OUT1, 'Out1 ±1 SD band', 'range'),
                self::key(SessionCharts::OUT2, 'Out2 measured'),
                self::key(SessionCharts::OUT2, 'Out2 ±1 SD band', 'range'),
                self::key(SessionCharts::MARK, 'Sum measured'),
                self::key(SessionCharts::MARK, 'Sum ±1 SD band', 'range'),
                ...$legend,
                self::key(SessionCharts::MARK, 'outside the evaluated range', 'faded'),
                self::key(SessionCharts::MARK, 'evaluated range 1 to 8 kHz', 'dash'),
            ],
        ];
    }

    /**
     * Index 0 Out1, 1 Out2, 2 sum: the mean c1-xo take minus the mean a2-full take as [log10(Hz), dB], and its band
     * ± √(s_xo² + s_full²). The sum compares the c1-xo shot with both outputs to the complex mean of the a2-full solo
     * shots. A note instead when the takes or the sum shot are missing or the grids differ.
     *
     * @return list<array{list<array{float, float}>, list<array{float, float, float}>}>|string
     */
    private function measuredFilters(): array|string
    {
        $full = $this->named('/^a2-full-\d+$/');
        $crossover = $this->named('/^c1-xo-\d+$/');
        if (\count($full) < 2 || \count($crossover) < 2) {
            return 'No c1-xo and a2-full takes for a measured line.';
        }
        foreach ($crossover as $name) {
            if (\count($this->takes[$name]['shots']) < 3) {
                return 'No c1-xo and a2-full takes for a measured line.';
            }
        }
        $ways = [];
        foreach ([[[0], [0]], [[1], [1]], [[0, 1], [2]]] as [$fullShots, $crossoverShots]) {
            $f = Statistics::deviation($this->complexPerTake($full, $fullShots));
            $c = Statistics::deviation($this->complexPerTake($crossover, $crossoverShots));
            if (array_column($f, 0) !== array_column($c, 0)) {
                return 'Take grids differ; no measured line.';
            }
            $mean = $band = [];
            foreach ($c as $i => [$x, $cLow, , $cMean]) {
                $difference = $cMean - $f[$i][3];
                $sd = sqrt(($cMean - $cLow) ** 2 + ($f[$i][3] - $f[$i][1]) ** 2);
                $mean[] = [$x, $difference];
                $band[] = [$x, $difference - $sd, $difference + $sd];
            }
            $ways[] = [$mean, $band];
        }

        return $ways;
    }

    /**
     * Per named take the complex mean of the listed shots with their aligned delay put back, 1/12-octave smoothed,
     * as [log10(Hz), dB] within the plot range. The mean, not the sum, so two full-range solo shots stand for one
     * box and compare to a crossover sum shot at 0 dB.
     *
     * @param list<string>        $names
     * @param non-empty-list<int> $shots
     *
     * @return list<list<array{float, float}>>
     */
    private function complexPerTake(array $names, array $shots): array
    {
        $lines = [];
        foreach ($names as $name) {
            $transfers = TakeSet::fromArray($this->takes[$name])->transfers;
            $sum = ComplexResponse::fromTransfer($transfers[$shots[0]]);
            foreach (\array_slice($shots, 1) as $k) {
                $sum = $sum->plus(ComplexResponse::fromTransfer($transfers[$k]));
            }
            $smoothed = $sum->scaled(-20 * log10(\count($shots)))->smoothed(1 / 12);
            $line = [];
            foreach ($smoothed->freqs as $i => $hz) {
                if ($hz >= self::PLOT_FROM_HZ && $hz <= self::PLOT_TO_HZ) {
                    $line[] = [log10($hz), $smoothed->db[$i]];
                }
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * The y at $x, interpolated linearly between the neighbouring points; NAN outside the points.
     *
     * @param list<array{float, float}> $points
     */
    private static function at(array $points, float $x): float
    {
        foreach ($points as $i => [$x1, $y1]) {
            if ($i > 0 && $x1 >= $x) {
                [$x0, $y0] = $points[$i - 1];

                return $y0 + ($y1 - $y0) * ($x - $x0) / ($x1 - $x0);
            }
        }

        return \NAN;
    }

    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function align(): array
    {
        $section = self::section(
            'align',
            'Align per take',
            'One dot per take: the shift align would give Out2. A mic that can judge alignment puts the dots of a group close together, inside their band.',
            'What align would do for each crossover take with nothing planted: shift Out2 by S samples (y) so both ways add up best at the crossover, keeping or also inverting its polarity. Inverting and shifting half a period (ca. 10 samples at 2.5 kHz) sound nearly the same, so two dots that far apart in different colours are one answer the mic cannot tell apart. A group of three or more runs gets a band where a further run of the same group lands with 95 % probability; session B\'s mode Q needs it at most ±3 samples wide at R1. p1-align-* stood at R1 and p2-align-* at R2 of session B run 2 (Rig geometry); a2-full, a3-cut and c1-xo are session A.',
        );
        $names = $points = $refused = $groups = $answers = $missing = [];
        foreach ($this->named(self::ALIGN_TAKES) as $name) {
            $take = $this->takes[$name];
            if (!array_key_exists('align', $take)) {
                $missing[] = $name;
                continue;
            }

            // Solving from the 1/48-octave points aliases the delay, as measured in session B.
            $solution = $take['align'];
            if (null === $solution) {
                $refused[] = "$name: no clear arrival";
                continue;
            }
            $groups[self::group($name)][\count($names)] = (float) $solution['delay'];
            $answers[self::group($name)][] = \sprintf('%s (%s)', self::signed((float) $solution['delay'], 0), $solution['invert'] ? 'shift and invert' : 'shift');
            $points[] = new Point(\count($names), $solution['delay'], $solution['invert'] ? SessionCharts::OUT2 : SessionCharts::OUT1, SessionCharts::DOT);
            $names[] = $name;
        }
        $note = [] === $missing ? null : 'No align solution in '.implode(', ', $missing).'. Re-analyse these takes with tools/reanalyse-take.php.';
        if ([] === $names) {
            return [...$section, 'note' => $note ?? 'No align take with an onset on both ways.', 'list' => $refused];
        }
        $bands = $results = [];
        foreach ($groups as $group => $delays) {
            $count = \count($delays);
            $half = Statistics::predictionHalfWidth(array_values($delays));
            if (null === $half || $count < self::MIN_BAND_RUNS) {
                $results[] = \sprintf('%s (%d %s): %s, too few takes for a band.', $group, $count, 1 === $count ? 'take' : 'takes', implode(' and ', $answers[$group]));
                continue;
            }
            [$mean] = Statistics::meanAndSigma(array_values($delays));
            $results[] = \sprintf('%s (%d takes): a further take lands within ± %.1f samples of the mean %s (95 %%).', $group, $count, $half, self::signed($mean));
            [$x0, $x1] = [min(array_keys($delays)) - 0.4, max(array_keys($delays)) + 0.4];
            $bands[] = new Band([[$x0, $mean - $half, $mean + $half], [$x1, $mean - $half, $mean + $half]], SessionCharts::MARK.SessionCharts::BAND_FILL_FADED, SessionCharts::MARK);
        }

        $legend = [self::key(SessionCharts::OUT1, 'shift only', 'dot'), self::key(SessionCharts::OUT2, 'shift and invert Out2', 'dot')];
        if ([] !== $bands) {
            $legend[] = self::key(SessionCharts::MARK, '95 % prediction band of one more run, per take group', 'range');
        }

        $atR1 = array_values($groups['p1-align'] ?? []);
        $atR2 = array_values($groups['p2-align'] ?? []);
        if ([] !== $atR1 && [] !== $atR2) {
            [$r1] = Statistics::meanAndSigma($atR1);
            [$r2] = Statistics::meanAndSigma($atR2);
            $results[] = \sprintf('R1 → R2 moved the mean by %s samples (A7).', self::signed($r2 - $r1));
        }
        if ([] !== $refused) {
            $results[] = 'No answer for '.implode('; ', $refused).'.';
        }

        return [...$section, 'result' => implode(' ', $results), 'svg' => SessionCharts::takeChart($names, [$points], 'samples', $bands), 'note' => $note, 'list' => $refused, 'legend' => $legend];
    }

    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>}
     */
    private function verify(): array
    {
        $section = self::section(
            'verify',
            'Verify per case',
            'Each chart compares the measured sum after applying the correction with the predicted sum. Dots are the third-octave band levels the verdict judges; a dot outside the band fails. The curve may leave the band between bands. Faded curves lie outside the evaluated range. Zoom chart below: the evaluated range.',
            'The prediction is made from the full FFT bins of both solo shots with the proposed delay and polarity applied. The verdict compares third-octave bands after removing the mean level difference; the acceptance band is the prediction ± 1 dB shifted by that difference.',
        );
        if ([] === $this->cases) {
            return [...$section, 'note' => 'No verification cases in these directories.'];
        }

        $panels = $results = [];
        foreach ($this->cases as $case) {
            $align = json_decode((string) file_get_contents($case['alignPath']), true, flags: \JSON_THROW_ON_ERROR);
            $solution = $align['align'];
            $prediction = $align['align_prediction'];
            $sum = TakeSet::read($case['verifyPath'])->transfers[2];
            $measured = Tuning::curve(ComplexResponse::fromTransfer($sum));
            [$from, $to] = [(float) $solution['from'], (float) $solution['to']];
            $predicted = new Response($prediction['freqs'], $prediction['db']);
            $verdict = Tuning::bandVerdict($sum->bands, $predicted, $from, $to);
            $worst = $verdict['worst'];
            if (null === $worst) {
                $results[] = $case['case'].' has too few bands for a verdict.';
            } else {
                $deviations = array_column($verdict['bands'], 'deviation', 'label');
                $results[] = \sprintf(
                    '%s %s, worst %.2f dB at %s (limit %.1f dB).',
                    $case['case'],
                    $verdict['pass'] ? 'pass' : 'fail',
                    abs($deviations[$worst]),
                    str_replace('kHz', ' kHz', $worst),
                    $verdict['limit'],
                );
            }

            $shift = $verdict['bandOffset'];
            $limit = $verdict['limit'];
            $band = [];
            foreach ($prediction['freqs'] as $i => $hz) {
                if ($hz >= $from && $hz <= $to) {
                    $level = $prediction['db'][$i] + $shift;
                    $band[] = [log10($hz), $level - $limit, $level + $limit];
                }
            }
            $bands = \count($band) > 1 ? [new Band($band, SessionCharts::MARK.SessionCharts::BAND_FILL, SessionCharts::MARK.SessionCharts::FADED)] : [];

            // A dot outside the band is a band the verdict fails.
            $dots = [];
            foreach ($verdict['bands'] as $row) {
                $dots[] = new Point(log10($row['hz']), $predicted->at($row['hz']) + $shift + $row['deviation'], SessionCharts::OUT1, SessionCharts::DOT);
            }

            $lines = [
                ...self::verificationLines($prediction, SessionCharts::MARK, $from, $to),
                ...self::verificationLines($measured, SessionCharts::OUT1, $from, $to),
            ];
            if ([] !== $dots) {
                $lines[] = new Line($dots, size: 0);
            }
            $upper = SessionCharts::frequencyPlot($lines, 'dB', SessionCharts::rangeMarks($from, $to), height: SessionCharts::SMALL_HEIGHT, bands: $bands);
            $panels[] = [
                'title' => $case['case'].' · '.$case['plant'],
                'svg' => SessionCharts::zoomChart($upper, $lines, $bands, [], 'dB', $from, $to),
            ];
        }

        return [...$section, 'result' => implode(' ', $results), 'panels' => $panels, 'legend' => [
            self::key(SessionCharts::OUT1, 'Measured sum'),
            self::key(SessionCharts::MARK, 'Predicted sum'),
            self::key(SessionCharts::MARK, 'acceptance band: prediction ± 1 dB after the band level offset', 'range'),
            self::key(SessionCharts::OUT1, 'measured third-octave band level, as judged', 'dot'),
            self::key(SessionCharts::MARK, 'outside the evaluated range', 'faded'),
            self::key(SessionCharts::MARK, 'evaluated range', 'dash'),
        ]];
    }

    /**
     * @param array{freqs: list<float>, db: list<float>} $curve
     *
     * @return list<Line>
     */
    private static function verificationLines(array $curve, string $color, float $from, float $to): array
    {
        $points = [];
        foreach ($curve['freqs'] as $i => $hz) {
            if ($hz >= self::PLOT_FROM_HZ && $hz <= self::PLOT_TO_HZ) {
                $points[] = [log10($hz), $curve['db'][$i]];
            }
        }
        $lines = [];
        foreach (SessionCharts::split($points, $from, $to) as $index => $part) {
            if (\count($part) > 1) {
                $lines[] = new Line($part, size: SessionCharts::THIN, color: 1 === $index ? $color : $color.SessionCharts::FADED);
            }
        }

        return $lines;
    }

    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function micChannels(): array
    {
        $section = self::section(
            'mic-channels',
            'Mic channels',
            'Near 1 means both channels carry one capsule; falling with frequency means two capsules a few cm apart.',
            'Coherence γ² between the two capture channels at 1/12 octave, the band is the random error band of γ² after Bendat & Piersol, γ² ± γ² · √2 (1 − γ²) / (|γ| √n_d) for n_d averaged segments: the headset as used in the takes (a2-full-2) and the built-in mic of the notebook, which recorded speaker-test -t pink (pink noise, not periodic). The gate reads the gate range 1 to 4 kHz; faded outside. Zoom chart below: the gate range.',
        );
        if (null === $this->micChannels) {
            return [...$section, 'note' => 'No mic-channels.json in these directories.'];
        }
        $lines = $bands = [];
        foreach (['headset' => SessionCharts::OUT1, 'internal' => SessionCharts::OUT2] as $source => $color) {
            $points = [];
            foreach ($this->micChannels[$source]['points'] ?? [] as $point) {
                if ($point['hz'] >= self::PLOT_FROM_HZ * 0.99 && $point['hz'] <= self::PLOT_TO_HZ * 1.01) {
                    $points[] = [log10($point['hz']), $point['coherence']];
                }
            }
            $mean = Statistics::averaged($points);
            $segments = (int) ($this->micChannels[$source]['segments'] ?? 0);
            $band = array_map(static fn (array $p): array => [$p[0], ...Statistics::coherenceBand($p[1], $segments)], $mean);
            array_push($bands, ...SessionCharts::fadedBand($band, $color, self::FROM_HZ, self::GATE_TO_HZ));
            $lines[] = new Line($mean, size: SessionCharts::THIN, color: $color);
        }
        $upper = SessionCharts::frequencyPlot($lines, 'γ²', SessionCharts::rangeMarks(self::FROM_HZ, self::GATE_TO_HZ), 0.0, 1.0, bands: $bands);

        return [...$section, 'result' => $this->micChannelsResult(), 'svg' => SessionCharts::zoomChart($upper, $lines, $bands, [], 'γ²', self::FROM_HZ, self::GATE_TO_HZ, 0.0, 1.0), 'legend' => [
            self::key(SessionCharts::OUT1, 'headset mic, 1/12-octave mean'),
            self::key(SessionCharts::OUT1, 'headset mic, random error band of γ²', 'range'),
            self::key(SessionCharts::OUT2, 'notebook built-in mic, 1/12-octave mean'),
            self::key(SessionCharts::OUT2, 'notebook built-in mic, random error band of γ²', 'range'),
            self::key(SessionCharts::MARK, 'gate range 1 to 4 kHz', 'dash'),
        ]];
    }

    /**
     * The notebook's built-in speakers, three takes per mic at Master 0 dB with the Bose amplifier chain muted:
     * notebook-headset-1 to 3 by the headset mic on the Front Mic jack and notebook-internal-1 to 3 by the built-in
     * mic, one panel per mic.
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>}
     */
    private function notebookSpeakers(): array
    {
        $section = self::section(
            'notebook-speakers',
            'Notebook speakers',
            'Both mics hear the small drivers only from about 1 kHz up; below that the lines are the room floor. A thin band means the takes repeat.',
            '1/12-octave smoothed |H| of the left (Out1) and right (Out2) built-in speaker, periodic pink noise at Master 0 dB, the Bose amplifier chain muted. Line = mean of three takes, band = mean ± s, s the sample standard deviation (n − 1). Headset mic 83 cm high, 66 and 67 cm from the Bose woofers; built-in mic ch 1. Zoom chart below each panel: 1 to 8 kHz.',
        );
        $panels = ['Headset mic' => self::NOTEBOOK_HEADSET, 'Built-in mic' => self::NOTEBOOK_INTERNAL];
        if ([] !== array_diff([...self::NOTEBOOK_HEADSET, ...self::NOTEBOOK_INTERNAL], array_keys($this->takes))) {
            return [...$section, 'note' => 'No notebook-headset-* and notebook-internal-* takes in these directories.'];
        }
        $front = $this->takes[self::NOTEBOOK_HEADSET[0]]['shots'];
        $result = \sprintf(
            'Headset mic: Out1 coherent from %s to %s, Out2 from %s to %s, both together from %s to %s.',
            $front[0]['transfer']['coherent']['from'],
            $front[0]['transfer']['coherent']['to'],
            $front[1]['transfer']['coherent']['from'],
            $front[1]['transfer']['coherent']['to'],
            $front[2]['transfer']['coherent']['from'],
            $front[2]['transfer']['coherent']['to'],
        );

        return [...$section, 'result' => $result, 'panels' => array_map(
            fn (string $mic, array $names): array => ['title' => $mic, 'svg' => $this->meanBandChart($names)],
            array_keys($panels),
            array_values($panels),
        ), 'legend' => [
            self::key(SessionCharts::OUT1, 'Out1 (left), mean in dB of the takes'),
            self::key(SessionCharts::OUT1, 'Out1 ±1 SD band of the takes', 'range'),
            self::key(SessionCharts::OUT2, 'Out2 (right), mean in dB of the takes'),
            self::key(SessionCharts::OUT2, 'Out2 ±1 SD band of the takes', 'range'),
            self::key(SessionCharts::OUT1.SessionCharts::FADED, 'band outside the evaluated range', 'faded'),
            self::key(SessionCharts::MARK, 'evaluated range 1 to 8 kHz', 'dash'),
        ]];
    }

    /**
     * Out1 and Out2 of several takes as mean lines with a ±1 SD band, the band faded outside the evaluated range,
     * and the zoom chart of that range below.
     *
     * @param list<string> $names at least two takes
     */
    private function meanBandChart(array $names): string
    {
        return $this->bandChart([[$names, 0, SessionCharts::OUT1], [$names, 1, SessionCharts::OUT2]]);
    }

    /**
     * One mean line with a ±1 SD band per series, the band faded outside the evaluated range, and the zoom chart of
     * that range below.
     *
     * @param list<array{list<string>, int, string}> $series takes (at least two), shot index and colour
     */
    private function bandChart(array $series): string
    {
        $lines = $bands = $zoomLines = $zoomBands = [];
        foreach ($series as [$names, $k, $color]) {
            $envelope = Statistics::deviation($this->perTake($names, $k));
            $band = array_map(static fn (array $e): array => [$e[0], $e[1], $e[2]], $envelope);
            $mean = array_map(static fn (array $e): array => [$e[0], $e[3]], $envelope);
            array_push($bands, ...SessionCharts::fadedBand($band, $color, self::FROM_HZ, self::TO_HZ));
            $lines[] = new Line($mean, size: SessionCharts::THIN, color: $color);
            $zoomBands[] = new Band(SessionCharts::split($band, self::FROM_HZ, self::TO_HZ)[1], $color.SessionCharts::BAND_FILL, $color.SessionCharts::FADED);
            $zoomLines[] = new Line(SessionCharts::split($mean, self::FROM_HZ, self::TO_HZ)[1], size: SessionCharts::THIN, color: $color);
        }

        return SessionCharts::zoomChart(SessionCharts::frequencyPlot($lines, 'dB', SessionCharts::rangeMarks(self::FROM_HZ, self::TO_HZ), bands: $bands), $zoomLines, $zoomBands);
    }

    /**
     * The Bose pair, the notebook speakers and all four together, heard by the headset and the built-in mic: one
     * panel per mic, one line per speaker set, the Out1+Out2 shot averaged over the takes of a set.
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>}
     */
    private function speakerMicMatrix(): array
    {
        $section = self::section(
            'speaker-mic-matrix',
            'Speaker and mic matrix',
            'Per mic, the Bose alone, the notebook speakers alone and all four together, both channels playing. Compare levels within one panel only: the two mics run at different gains.',
            '1/12-octave smoothed |H| of the Out1+Out2 shot at Master 0 dB, mean over the takes of a set with a ±1 SD band, zoom on 1 to 8 kHz below. Headset mic 83 cm high, 66 and 67 cm from the Bose woofers; built-in mic ch 1. Bose: bose-headset-1 to 3 and bose-internal-1 to 3; notebook: notebook-headset-1 to 3 and notebook-internal-1 to 3; all: all-headset-1 to 3 and all-internal-1 to 3.',
        );
        $names = array_merge(...array_merge(...array_map(array_values(...), array_values(self::MATRIX))));
        if ([] !== array_diff($names, array_keys($this->takes))) {
            return [...$section, 'note' => 'No matrix takes in these directories.'];
        }
        $colors = ['Bose' => SessionCharts::OUT1, 'Notebook' => SessionCharts::OUT2, 'All' => SessionCharts::MARK];
        $panels = $gains = [];
        foreach (self::MATRIX as $mic => $sets) {
            $means = $series = [];
            foreach ($sets as $set => $takes) {
                $means[$set] = $this->sumMean($takes);
                $series[] = [$takes, 2, $colors[$set]];
            }
            $gains[] = ($means['All'] ?? throw new \LogicException('MATRIX lacks an All set.')) - ($means['Bose'] ?? throw new \LogicException('MATRIX lacks a Bose set.'));
            $panels[] = ['title' => $mic, 'svg' => $this->bandChart($series)];
        }
        $result = \sprintf(
            'All speakers over the Bose alone at 1 to 4 kHz: headset mic %s dB, built-in mic %s dB.',
            self::signed($gains[0]),
            self::signed($gains[1]),
        );

        return [...$section, 'result' => $result, 'panels' => $panels, 'legend' => [
            self::key(SessionCharts::OUT1, 'Bose 301 pair'),
            self::key(SessionCharts::OUT2, 'Notebook speakers'),
            self::key(SessionCharts::MARK, 'All four together'),
        ]];
    }

    /**
     * A 2 kHz crossover between the Bose boxes, then a planted polarity flip and a planted delay on the high side,
     * each fixed by the step's own proposal: one panel per test, 3 takes per set.
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>}
     */
    private function crossover(): array
    {
        $section = self::section(
            'crossover',
            'Crossover and alignment',
            'The crossover panel shows low falling and high rising through 2 kHz. In the polarity and delay panels the fixed sum should lie on the crossover sum, the planted error below it.',
            'Bose pair at the headset mic, Master 0 dB. LK −24 at 2 kHz: lpf on Out1 (left box), hpf on Out2 (right box), written with tune set; the boxes stand 1 m apart, so this tests the filters and the steps, not one two-way speaker. Polarity: Out2 inverted, then tune phase and apply. Delay: Out2 48 samples (1.0 ms) late, then tune align --runs=3 and apply. 1/12-octave smoothed |H|, mean over 3 takes with a ±1 SD band, zoom on 1 to 8 kHz below. Takes xo, xo-flip, xo-fixed-flip, xo-delay, xo-fixed-delay, 1 to 3 each.',
        );
        $names = array_merge(...array_values(self::CROSSOVER));
        if ([] !== array_diff($names, array_keys($this->takes))) {
            return [...$section, 'note' => 'No crossover takes in these directories.'];
        }
        $sets = self::CROSSOVER;
        $panels = [
            ['title' => 'Crossover', 'svg' => $this->bandChart([[$sets['xo'], 0, SessionCharts::OUT1], [$sets['xo'], 1, SessionCharts::OUT2], [$sets['xo'], 2, SessionCharts::MARK]])],
            ['title' => 'Polarity', 'svg' => $this->bandChart([[$sets['xo'], 2, SessionCharts::MARK], [$sets['flip'], 2, SessionCharts::OUT2], [$sets['fixed-flip'], 2, SessionCharts::OUT1]])],
            ['title' => 'Delay', 'svg' => $this->bandChart([[$sets['xo'], 2, SessionCharts::MARK], [$sets['delay'], 2, SessionCharts::OUT2], [$sets['fixed-delay'], 2, SessionCharts::OUT1]])],
        ];
        $base = $this->sumMean($sets['xo']);
        $result = \sprintf(
            'Sum at 1 to 4 kHz against the crossover alone: polarity flip %s dB, fixed %s dB; delay %s dB, fixed %s dB.',
            self::signed($this->sumMean($sets['flip']) - $base),
            self::signed($this->sumMean($sets['fixed-flip']) - $base),
            self::signed($this->sumMean($sets['delay']) - $base),
            self::signed($this->sumMean($sets['fixed-delay']) - $base),
        );

        return [...$section, 'result' => $result, 'panels' => $panels, 'legend' => [
            self::key(SessionCharts::MARK, 'Crossover sum (polarity, delay: reference)'),
            self::key(SessionCharts::OUT1, 'Low alone (Out1) / fixed'),
            self::key(SessionCharts::OUT2, 'High alone (Out2) / planted error'),
        ]];
    }

    /**
     * The mean level at 1 to 4 kHz of the Out1+Out2 shot, averaged over takes.
     *
     * @param list<string> $names at least two takes
     */
    private function sumMean(array $names): float
    {
        $mean = array_map(static fn (array $e): array => [$e[0], $e[3]], Statistics::deviation($this->perTake($names, 2)));

        return self::bandMean($mean, self::FROM_HZ, self::GATE_TO_HZ);
    }

    /**
     * The mean level of a curve between two frequencies, both included.
     *
     * @param list<array{float, float}> $curve points as [log10(Hz), dB], as smoothed() returns them
     *
     * @throws \LogicException when no point lies in the range
     */
    private static function bandMean(array $curve, float $from, float $to): float
    {
        $values = array_column(array_filter($curve, static fn (array $p): bool => $p[0] >= log10($from) && $p[0] <= log10($to)), 1);
        if ([] === $values) {
            throw new \LogicException(\sprintf('No points between %s and %s Hz.', $from, $to));
        }

        return array_sum($values) / \count($values);
    }

    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    private static function section(string $id, string $title, string $read, string $method): array
    {
        return ['id' => $id, 'title' => $title, 'result' => null, 'read' => $read, 'method' => $method, 'svg' => null, 'note' => null, 'list' => [], 'legend' => []];
    }

    /**
     * A signed number with a real minus sign, +1.5 or −2.0.
     */
    private static function signed(float $value, int $decimals = 1): string
    {
        return str_replace('-', '−', \sprintf('%+.*f', $decimals, $value));
    }

    /**
     * The A2 verdict as HomeBoseTest::testA2TakesRepeat reads it: per way the widest min–max range over the takes in a
     * third-octave band from FROM_HZ to TO_HZ, and the range of the Out2 − Out1 delay.
     *
     * @param list<string> $names
     */
    private function repeatabilityResult(array $names): string
    {
        $worst = [];
        foreach ([0, 1] as $k) {
            $byLabel = [];
            foreach ($names as $name) {
                foreach (self::bands($this->takes[$name]['shots'][$k]) as $band) {
                    $byLabel[$band['label']][] = (float) $band['db'];
                }
            }
            $worst[$k] = [0.0, ''];
            foreach ($byLabel as $label => $values) {
                if (max($values) - min($values) > $worst[$k][0]) {
                    $worst[$k] = [max($values) - min($values), (string) $label];
                }
            }
        }
        $delays = [];
        foreach ($names as $name) {
            [$a, $b] = [$this->takes[$name]['shots'][0]['transfer'], $this->takes[$name]['shots'][1]['transfer']];
            if (isset($a['delay'], $b['delay'])) {
                $delays[] = (float) $b['delay'] - (float) $a['delay'];
            }
        }
        $delayRange = [] === $delays ? 0.0 : max($delays) - min($delays);
        [$range, $label] = $worst[0][0] >= $worst[1][0] ? $worst[0] : $worst[1];
        $verdict = match (true) {
            $range > self::A2_LIMIT => "fail at $label",
            $delayRange > self::A2_LIMIT => 'fail in the delay',
            default => 'pass',
        };

        return \sprintf(
            'From 1 to 8 kHz the %d takes stay within %.2f dB of each other in every third-octave band (Out1 %.2f, Out2 %.2f dB), and Out2 − Out1 within %.2f samples: %s, limits 0.5 dB and 0.5 samples.',
            \count($names),
            $range,
            $worst[0][0],
            $worst[1][0],
            $delayRange,
            $verdict,
        );
    }

    /**
     * The A3 verdict as HomeBoseTest::testA3CutMatchesThePrediction reads it: the worst |measured − predicted|
     * change over the third-octave bands of shot 0 from FROM_HZ to TO_HZ.
     *
     * @param array<string, mixed> $baseTake
     * @param array<string, mixed> $cutTake
     */
    private static function cutResult(array $baseTake, array $cutTake): string
    {
        $predictedCut = Chain::output($cutTake['settings']['out1']);
        $predictedBase = Chain::output($baseTake['settings']['out1']);
        $base = array_column(self::bands($baseTake['shots'][0]), 'db', 'label');
        [$worst, $at] = [0.0, ''];
        foreach (self::bands($cutTake['shots'][0]) as $band) {
            if (!isset($base[$band['label']])) {
                continue;
            }
            $predicted = $predictedCut->db($band['hz']) - $predictedBase->db($band['hz']);
            $error = abs($band['db'] - $base[$band['label']] - $predicted);
            if ($error > $worst) {
                [$worst, $at] = [$error, $band['label']];
            }
        }

        return \sprintf(
            'The measured change stays within %.2f dB of the prediction in every third-octave band from 1 to 8 kHz (worst at %s): %s, limit 1 dB.',
            $worst,
            str_replace('kHz', ' kHz', $at),
            $worst > self::A3_LIMIT ? 'fail at '.str_replace('kHz', ' kHz', $at) : 'pass',
        );
    }

    /**
     * Per mic the lowest and highest third-octave γ² of the gate range FROM_HZ to GATE_TO_HZ; no threshold, since no
     * code defines one.
     */
    private function micChannelsResult(): ?string
    {
        $parts = [];
        foreach (['headset' => 'headset', 'internal' => 'notebook built-in mic'] as $source => $label) {
            $values = [];
            foreach ($this->micChannels[$source]['bands'] ?? [] as $band) {
                if ($band['hz'] >= self::FROM_HZ * 0.99 && $band['hz'] <= self::GATE_TO_HZ * 1.01) {
                    $values[] = (float) $band['coherence'];
                }
            }
            if ([] !== $values) {
                // three decimals where γ² is close to 1, else two
                $decimals = min($values) > 0.99 ? 3 : 2;
                $parts[] = \sprintf('%s %.*f to %.*f', $label, $decimals, min($values), $decimals, max($values));
            }
        }

        return [] === $parts ? null : 'γ² from 1 to 4 kHz: '.implode(', ', $parts).'.';
    }

    /**
     * @return list<string> take names matching $pattern, in directory and name order
     */
    private function named(string $pattern): array
    {
        return array_values(array_filter(array_keys($this->takes), static fn (string $n): bool => 1 === preg_match($pattern, $n)));
    }

    /**
     * Shots 0 and 1 play one different output each.
     *
     * @param array<string, mixed> $take
     */
    private static function twoWays(array $take): bool
    {
        $outputs = array_map(static fn (array $shot): array => (array) ($shot['outputs'] ?? []), \array_slice($take['shots'], 0, 2));

        return 2 === \count($outputs) && 1 === \count($outputs[0]) && 1 === \count($outputs[1]) && $outputs[0] !== $outputs[1];
    }

    /**
     * The geometry's Out2 minus Out1 in samples, null when the rig has no such reading yet.
     */
    private static function offset(RigGeometry $geometry): ?float
    {
        foreach ($geometry->derived() as $row) {
            if ('Out1 arrives later than Out2' === $row['name']) {
                return -$row['value'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $shot
     *
     * @return list<array{hz: float, label: string, db: float}>
     */
    private static function bands(array $shot): array
    {
        return array_values(array_filter(
            $shot['transfer']['bands'],
            static fn (array $band): bool => $band['hz'] >= self::FROM_HZ * 0.99 && $band['hz'] <= self::TO_HZ * 1.01,
        ));
    }

    /**
     * The shot's |H| from $from to $to Hz, power-averaged over 1/$perOctave octave around each analysis point.
     *
     * Each point averages 10^(dB/10) of every point within half the smoothing width of it, so on the 1/48-octave
     * grid of Transfer::points() 1/12 octave spans two points to either side. A shot without points falls back to
     * its third-octave bands from FROM_HZ to TO_HZ.
     *
     * @param array<string, mixed> $shot take shot with points [Hz, dB, phase°, γ²] and transfer bands
     *
     * @return list<array{float, float}> points as [log10(Hz), dB]
     */
    public static function smoothed(array $shot, int $perOctave = 12, float $from = self::FROM_HZ, float $to = self::TO_HZ): array
    {
        if (!isset($shot['points']) || [] === $shot['points']) {
            return self::bandPoints($shot);
        }
        $half = 1 / (2 * $perOctave) + 1e-9;
        $all = array_map(static fn (array $p): array => [log((float) $p[0], 2), (float) $p[1]], $shot['points']);
        $smoothed = [];
        foreach ($shot['points'] as $point) {
            $hz = (float) $point[0];
            if ($hz < $from * 0.99 || $hz > $to * 1.01) {
                continue;
            }
            $centre = log($hz, 2);
            $sum = 0.0;
            $count = 0;
            foreach ($all as [$octave, $db]) {
                if (abs($octave - $centre) <= $half) {
                    $sum += 10 ** ($db / 10);
                    ++$count;
                }
            }
            $smoothed[] = [log10($hz), 10 * log10($sum / $count)];
        }

        return $smoothed;
    }

    /**
     * The smoothed |H| of shot $k of each named take, one line per take.
     *
     * @param list<string> $names
     *
     * @return list<list<array{float, float}>>
     */
    private function perTake(array $names, int $k, int $perOctave = 12): array
    {
        return array_map(fn (string $name): array => self::smoothed($this->takes[$name]['shots'][$k], $perOctave, self::PLOT_FROM_HZ, self::PLOT_TO_HZ), $names);
    }

    /**
     * A take's group: its name without the trailing run number, c1-xo for c1-xo-3.
     */
    private static function group(string $name): string
    {
        return preg_replace('/-\d+$/', '', $name) ?? $name;
    }

    /**
     * The tape-measure predictions of the arrivals caption, the default geometry first, then one per position.
     */
    private function predictions(): string
    {
        $parts = [];
        if (null !== $this->geometryOffset) {
            $parts[] = \sprintf('Out2 is farther from the mic, %s samples', self::signed($this->geometryOffset, 0));
        }
        foreach ($this->offsets as $prefix => $offset) {
            if (null !== $offset) {
                $parts[] = \sprintf('%s-* takes %s samples', $prefix, self::signed($offset, 0));
            }
        }

        return implode('; ', $parts);
    }

    /**
     * One legend entry; kind is line, faded, dash, dot or range.
     *
     * @return array{color: string, label: string, kind: string}
     */
    private static function key(string $color, string $label, string $kind = 'line'): array
    {
        return ['color' => $color, 'label' => $label, 'kind' => $kind];
    }

    /**
     * One row per take group: a dot per take, nudged apart vertically, and under them a bar from mean − s to
     * mean + s with end ticks; x is the deviation in samples, zero dashed.
     *
     * @param array<string, non-empty-list<float>> $byGroup values by take group, first group on top
     */
    private static function stripChart(string $measure, array $byGroup, string $color): string
    {
        $names = array_keys($byGroup);
        $count = \count($names);
        $series = $ends = [0.0];
        $lines = [];
        foreach ($names as $i => $group) {
            $y = $count - 1 - $i;
            $values = $byGroup[$group];
            [$mean, $sigma] = Statistics::meanAndSigma($values);
            $level = $y - 0.3;
            $lines[] = new Line([[$mean - $sigma, $level], [$mean + $sigma, $level]], size: SessionCharts::THICK, color: $color);
            foreach ([$mean - $sigma, $mean + $sigma] as $end) {
                $lines[] = new Line([[$end, $level - 0.07], [$end, $level + 0.07]], size: SessionCharts::THIN, color: $color);
            }
            $dots = [];
            foreach ($values as $k => $value) {
                $dots[] = new Point($value, $y + 0.05 + (\count($values) > 1 ? ($k / (\count($values) - 1) - 0.5) * 0.24 : 0.0), $color, SessionCharts::DOT);
            }
            $lines[] = new Line($dots, size: 0);
            array_push($series, ...$values);
            array_push($ends, $mean - $sigma, $mean + $sigma);
        }
        $all = [...$series, ...$ends];
        [$low, $high, $steps] = SessionCharts::niceRange(min($all) - 2, max($all) + 2);
        $step = ($high - $low) / $steps;
        $ticks = array_map(static fn (int $i): float => $low + $i * $step, range(0, $steps));
        $label = fn (float $y): string => abs($y - round($y)) > 0.01 ? '' : ($names[$count - 1 - (int) round($y)] ?? '');

        return (new Chart(
            width: SessionCharts::WIDTH,
            height: 110 + 70 * $count,
            background: null,
            color: 'currentColor',
            fontSize: 13,
            fontFamily: 'Inter, sans-serif',
            grid: new Grid(lines: 2 * $count),
            yAxis: new YAxis(minValue: -0.5, maxValue: $count - 0.5, labelMargin: 60, formatter: $label),
            xAxis: new XAxis(data: $ticks, title: \sprintf('%s: Out2 later than predicted, samples (48 = 1 ms)', ucfirst($measure)), minValue: $low, maxValue: $high, annotations: [new XAxisLineAnnotation(x: 0.0, color: SessionCharts::MARK, size: 1, dash: '4 4', labelBackgroundColor: 'none')], formatter: fn (float $v): string => SessionReport::number($v)),
            series: [new Lines($lines)],
            bottomMargin: 55,
        ))->render();
    }

    /**
     * @param array<string, mixed> $shot
     *
     * @return list<array{float, float}>
     */
    private static function bandPoints(array $shot): array
    {
        return array_map(static fn (array $band): array => [log10($band['hz']), (float) $band['db']], self::bands($shot));
    }

    /**
     * Axis label of log10(Hz); public because the chart library calls formatters bound to its axis.
     */
    public static function hz(float $x): string
    {
        $hz = 10 ** $x;

        return $hz >= 1000 ? self::number(round($hz / 100) / 10).'k' : (string) round($hz);
    }

    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}
