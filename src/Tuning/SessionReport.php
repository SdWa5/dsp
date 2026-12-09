<?php

namespace App\Tuning;

use App\Filter\Chain;
use App\Measurement\Excitation;
use Maantje\Charts\Annotations\XAxis\XAxisLineAnnotation;
use Maantje\Charts\Annotations\YAxis\YAxisLineAnnotation;
use Maantje\Charts\Chart;
use Maantje\Charts\Grid;
use Maantje\Charts\Line\Line;
use Maantje\Charts\Line\Lines;
use Maantje\Charts\Line\Point;
use Maantje\Charts\Serie;
use Maantje\Charts\XAxis;
use Maantje\Charts\YAxis;

/**
 * The plots of the home session report: repeatability, a planted cut, arrivals, the align solution per take and
 * the coherence of the two capture channels, from the take fixtures of one or more session directories.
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
    public const ALIGN_TAKES = '/^c1-xo-|-align-/';
    /** Pass limits of A2 (dB per third-octave band and samples of delay) and A3 (dB), as in HomeBoseTest */
    private const A2_LIMIT = 0.5;
    private const A3_LIMIT = 1.0;
    /** Fewest runs of a take group that get an align band; with two, t = 12.7 makes it wider than the chart */
    private const MIN_BAND_RUNS = 3;
    /** Two-sided 95 % quantiles of Student's t by degrees of freedom; more than 9 use the last (conservative) */
    private const T95 = [1 => 12.706, 2 => 4.303, 3 => 3.182, 4 => 2.776, 5 => 2.571, 6 => 2.447, 7 => 2.365, 8 => 2.306, 9 => 2.262];

    private const WIDTH = 860;
    private const HEIGHT = 360;
    private const SMALL_HEIGHT = 220;
    private const OUT1 = '#2a78b8';
    private const OUT2 = '#d9822b';
    /** Hex alpha of a band's fill inside and outside the evaluated range */
    private const BAND_FILL = '4d';
    private const BAND_FILL_FADED = '1a';
    private const MARK = '#7a7a7a';
    private const GRID_LINES = 6;
    /** Hex alpha appended to a colour for the parts outside the evaluated range */
    private const FADED = '40';

    /** @var array<string, array<string, mixed>> raw take JSON by name, in directory and name order */
    private array $takes = [];
    private ?float $geometryOffset = null;
    /** @var array<string, float|null> tape-measure offset by take name prefix, from geometry-<prefix>.json */
    private array $offsets = [];
    /** @var array<string, array{bands: list<array{hz: float, coherence: float}>, points: list<array{hz: float, coherence: float}>, segments: int}>|null */
    private ?array $micChannels = null;

    /**
     * @param list<string> $dirs fixture directories with take JSON, geometry.json and mic-channels.json; a
     *                           geometry-<prefix>.json holds the rig of the takes named <prefix>-*, such as
     *                           geometry-p2.json for a second mic position
     */
    public function __construct(array $dirs)
    {
        foreach ($dirs as $dir) {
            $found = 0;
            foreach (glob(rtrim($dir, '/').'/*.json') ?: [] as $path) {
                $name = basename($path, '.json');
                $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
                if ('geometry' === $name) {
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
        }
    }

    /**
     * @return list<array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}>
     */
    public function sections(): array
    {
        return [
            $this->repeatability(),
            $this->cut(),
            $this->arrivals(),
            $this->align(),
            $this->micChannels(),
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
        $sources = $levels = $periods = $rates = $seeds = [];
        foreach ($this->takes as $name => $take) {
            $rate = (int) ($take['rate'] ?? 0);
            $rates[$rate] = true;
            $periods[(int) ($take['periods'] ?? 0)] = true;
            $levels[self::number((float) ($take['level'] ?? 0.0))][] = $name;
            if ('laptop' === ($take['rig'] ?? null)) {
                $sources['laptop'] = $rate;
                $seeds[(int) ($take['seed'] ?? 1)] = true;
            } else {
                $sources['device'] = $rate;
            }
        }

        $played = [];
        if (isset($sources['laptop'])) {
            $played[] = \sprintf(
                'periodic pink noise (%d-sample period, %.2f s, seed %s)',
                Excitation::PERIOD,
                Excitation::PERIOD / max(1, $sources['laptop']),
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
        $lines = $bands = $zoomLines = $zoomBands = [];
        foreach ([0 => self::OUT1, 1 => self::OUT2] as $k => $color) {
            $envelope = self::deviation($this->perTake($names, $k));
            $band = array_map(static fn (array $e): array => [$e[0], $e[1], $e[2]], $envelope);
            $mean = array_map(static fn (array $e): array => [$e[0], $e[3]], $envelope);
            array_push($bands, ...self::fadedBand($band, $color, self::FROM_HZ, self::TO_HZ));
            $lines[] = new Line($mean, size: 2, color: $color);
            $zoomBands[] = new Band(self::split($band, self::FROM_HZ, self::TO_HZ)[1], $color.self::BAND_FILL, $color.self::FADED);
            $zoomLines[] = new Line(self::split($mean, self::FROM_HZ, self::TO_HZ)[1], size: 2, color: $color);
        }
        $svg = self::zoomChart(self::frequencyPlot($lines, 'dB', self::rangeMarks(self::FROM_HZ, self::TO_HZ), bands: $bands), $zoomLines, $zoomBands);

        return [...$section, 'result' => $this->repeatabilityResult($names), 'svg' => $svg, 'legend' => [
            self::key(self::OUT1, 'Out1 (low way), mean in dB of the takes'),
            self::key(self::OUT1, 'Out1 ±1 SD band of the takes', 'range'),
            self::key(self::OUT2, 'Out2 (high way), mean in dB of the takes'),
            self::key(self::OUT2, 'Out2 ±1 SD band of the takes', 'range'),
            self::key(self::OUT1.self::FADED, 'outside the evaluated range', 'faded'),
            self::key(self::MARK, 'evaluated range 1 to 8 kHz', 'dash'),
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

        $bands = [new Band($tolerance, self::MARK.self::BAND_FILL_FADED, self::MARK)];
        $repeats = $this->perTake($this->named('/^a2-full-\d+$/'), 0);
        if (\count($repeats) > 1 && array_column($repeats[0], 0) === array_column($measured, 0)) {
            $noise = [];
            foreach (self::deviation($repeats) as $i => [$x, $low, , $mean]) {
                // a3-cut minus a2-full-1: the difference of two takes that each scatter by s scatters by √2 · s
                $sd = M_SQRT2 * ($mean - $low);
                $noise[] = [$x, $measured[$i][1] - $sd, $measured[$i][1] + $sd];
            }
            array_push($bands, ...self::fadedBand($noise, self::OUT1, self::FROM_HZ, self::TO_HZ));
        }
        $peak = new XAxisLineAnnotation(x: log10(2520.0), color: self::MARK, size: 1, dash: '4 4', labelBackgroundColor: 'none');
        $upper = self::frequencyPlot([
            new Line($predicted, size: 2, color: 'currentColor'),
            new Line($measured, size: 3, color: self::OUT1),
        ], 'dB', [
            ...self::rangeMarks(self::FROM_HZ, self::TO_HZ),
            $peak,
        ], bands: $bands);

        return [...$section, 'result' => self::cutResult($baseTake, $cutTake), 'svg' => self::zoomChart($upper, [
            new Line(self::split($predicted, self::FROM_HZ, self::TO_HZ)[1], size: 2, color: 'currentColor'),
            new Line(self::split($measured, self::FROM_HZ, self::TO_HZ)[1], size: 2, color: self::OUT1),
        ], $bands, [$peak]), 'legend' => [
            self::key(self::OUT1, 'measured change'),
            self::key(self::OUT1, '± √2 · s band, s the sample standard deviation of the A2 takes', 'range'),
            self::key(self::OUT1.self::FADED, 'measured, outside the evaluated range', 'faded'),
            self::key('currentColor', 'predicted change'),
            self::key(self::MARK, 'acceptance band, prediction ± 1 dB', 'range'),
            self::key(self::MARK, 'evaluated range 1 to 8 kHz and the planted 2520 Hz', 'dash'),
        ]];
    }

    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    private function arrivals(): array
    {
        $measured = null !== $this->geometryOffset || [] !== array_filter($this->offsets, 'is_float');
        $section = self::section('arrivals', 'Arrivals', 'One dot per take; 0 means the sound arrives when the tape measure says. Upper chart: first sound, lower chart: loudest moment.', \sprintf(
            'Each take plays Out1 alone, then Out2 alone, and times when the sound of each box reaches the mic. A dot is how much later Out2 arrived than Out1, minus what the tape measure predicts for the take\'s mic position (%s). The time is read two ways, one chart each: the first sound of the box (upper chart, what align uses since 1.6.0) and its loudest moment (lower chart), which for Out1 is a wall reflection ca. 7 ms after its direct sound. 48 samples are 1 ms. One row per take group; the dots of a row are nudged up or down only so they do not hide each other, and the bar under them spans their mean ± s, s the sample standard deviation, its end ticks meeting when s is 0. Crossover takes (c1-xo) add the delay of the 2520 Hz filters.',
            $measured ? $this->predictions() : 'no geometry reading yet, so 0',
        ));
        $rows = $missing = $groups = [];
        foreach ($this->takes as $name => $take) {
            if (!self::twoWays($take)) {
                continue;
            }
            [$a, $b] = [$take['shots'][0]['transfer'], $take['shots'][1]['transfer']];
            if (!isset($a['onset'], $b['onset'])) {
                if (preg_match(self::ALIGN_TAKES, $name) || str_starts_with($name, 'a2-full-')) {
                    $missing[] = $name;
                }
                continue;
            }
            $group = self::group($name);
            $reference = $this->offsets[(string) strstr($name, '-', true)] ?? $this->geometryOffset ?? 0.0;
            $onset = $b['onset'] - $a['onset'] - $reference;
            $groups[$group]['first sound'][] = $onset;
            $row = \sprintf('%s: first sound %+.0f', $name, $onset);
            if (isset($a['delay'], $b['delay'])) {
                $peak = $b['delay'] - $a['delay'] - $reference;
                $groups[$group]['loudest'][] = $peak;
                $row .= \sprintf(', loudest %+.0f', $peak);
            }
            $rows[] = $row;
        }
        if ([] === $rows) {
            return [...$section, 'note' => 'No take with an onset on both ways.'];
        }
        $svg = $stats = [];
        foreach (['first sound' => self::OUT1, 'loudest' => self::OUT2] as $measure => $color) {
            $byGroup = array_filter(array_map(static fn (array $g): array => $g[$measure] ?? [], $groups));
            $svg[] = self::stripChart($measure, $byGroup, $color);
        }
        foreach (['first sound' => 'First sound, mean ± s from the tape-measure prediction: ', 'loudest' => 'Loudest moment: '] as $measure => $lead) {
            $parts = [];
            foreach ($groups as $group => $byMeasure) {
                if (!isset($byMeasure[$measure])) {
                    continue;
                }
                [$mean, $sigma] = self::meanAndSigma($byMeasure[$measure]);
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
                self::key(self::OUT1, 'first sound of a box (onset), one dot per take', 'dot'),
                self::key(self::OUT2, 'loudest moment (peak), one dot per take', 'dot'),
                self::key(self::MARK, 'mean ± s of the take group, under its dots'),
                self::key(self::MARK, $measured ? 'tape-measure prediction' : 'zero', 'dash'),
            ],
        ];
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
            'What align would do for each crossover take with nothing planted: shift Out2 by S samples (y) so both ways add up best at the crossover, keeping or also inverting its polarity. Inverting and shifting half a period (ca. 10 samples at 2.5 kHz) sound nearly the same, so two dots that far apart in different colours are one answer the mic cannot tell apart. A group of three or more runs gets a band where a further run of the same group lands with 95 % probability; session B\'s mode Q needs it at most ±3 samples wide at P1.',
        );
        $names = $points = $refused = $groups = $answers = $unanswered = [];
        foreach ($this->named(self::ALIGN_TAKES) as $name) {
            $set = TakeSet::fromArray($this->takes[$name]);
            try {
                $solution = Align::solveTransfers($set->transfers[0], $set->transfers[1]);
            } catch (\RuntimeException $e) {
                $refused[] = "$name: ".$e->getMessage();
                $unanswered[] = "$name (".$e->getMessage().')';
                continue;
            }
            if (null === $solution) {
                $refused[] = "$name: no clear arrival";
                $unanswered[] = "$name (no clear arrival)";
                continue;
            }
            $groups[self::group($name)][\count($names)] = (float) $solution['delay'];
            $answers[self::group($name)][] = \sprintf('%s (%s)', self::signed((float) $solution['delay'], 0), $solution['invert'] ? 'shift and invert' : 'shift');
            $points[] = new Point(\count($names), $solution['delay'], $solution['invert'] ? self::OUT2 : self::OUT1, 6);
            $names[] = $name;
        }
        if ([] === $names) {
            return [...$section, 'note' => 'No align take with an onset on both ways.', 'list' => $refused];
        }
        $bands = $results = [];
        foreach ($groups as $group => $delays) {
            $count = \count($delays);
            $half = self::predictionHalfWidth(array_values($delays));
            if (null === $half || $count < self::MIN_BAND_RUNS) {
                $results[] = \sprintf('%s (%d %s): %s, too few takes for a band.', $group, $count, 1 === $count ? 'take' : 'takes', implode(' and ', $answers[$group]));
                continue;
            }
            [$mean] = self::meanAndSigma(array_values($delays));
            $results[] = \sprintf('%s (%d takes): a further take lands within ± %.1f samples of the mean %s (95 %%).', $group, $count, $half, self::signed($mean));
            [$x0, $x1] = [min(array_keys($delays)) - 0.4, max(array_keys($delays)) + 0.4];
            $bands[] = new Band([[$x0, $mean - $half, $mean + $half], [$x1, $mean - $half, $mean + $half]], self::MARK.self::BAND_FILL_FADED, self::MARK);
        }

        $legend = [self::key(self::OUT1, 'shift only', 'dot'), self::key(self::OUT2, 'shift and invert Out2', 'dot')];
        if ([] !== $bands) {
            $legend[] = self::key(self::MARK, '95 % prediction band of one more run, per take group', 'range');
        }

        if ([] !== $unanswered) {
            $results[] = 'No answer: '.implode(', ', $unanswered).'.';
        }

        return [...$section, 'result' => implode(' ', $results), 'svg' => self::takeChart($names, [$points], 'samples', $bands), 'list' => $refused, 'legend' => $legend];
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
        foreach (['headset' => self::OUT1, 'internal' => self::OUT2] as $source => $color) {
            $points = [];
            foreach ($this->micChannels[$source]['points'] ?? [] as $point) {
                if ($point['hz'] >= self::PLOT_FROM_HZ * 0.99 && $point['hz'] <= self::PLOT_TO_HZ * 1.01) {
                    $points[] = [log10($point['hz']), $point['coherence']];
                }
            }
            $mean = self::averaged($points);
            $segments = (int) ($this->micChannels[$source]['segments'] ?? 0);
            $band = array_map(static fn (array $p): array => [$p[0], ...self::coherenceBand($p[1], $segments)], $mean);
            array_push($bands, ...self::fadedBand($band, $color, self::FROM_HZ, self::GATE_TO_HZ));
            $lines[] = new Line($mean, size: 2, color: $color);
        }
        $upper = self::frequencyPlot($lines, 'γ²', self::rangeMarks(self::FROM_HZ, self::GATE_TO_HZ), 0.0, 1.0, bands: $bands);

        return [...$section, 'result' => $this->micChannelsResult(), 'svg' => self::zoomChart($upper, $lines, $bands, [], 'γ²', self::FROM_HZ, self::GATE_TO_HZ, 0.0, 1.0), 'legend' => [
            self::key(self::OUT1, 'headset mic, 1/12-octave mean'),
            self::key(self::OUT1, 'headset mic, random error band of γ²', 'range'),
            self::key(self::OUT2, 'notebook built-in mic, 1/12-octave mean'),
            self::key(self::OUT2, 'notebook built-in mic, random error band of γ²', 'range'),
            self::key(self::MARK, 'gate range 1 to 4 kHz', 'dash'),
        ]];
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
            $at,
            $worst > self::A3_LIMIT ? "fail at $at" : 'pass',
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
     * A band split at $from and $to Hz: filled and outlined inside, faintly outside.
     *
     * @param list<array{float, float, float}> $points [log10(Hz), low, high], ascending
     * @param string                           $color  #rrggbb
     *
     * @return list<Band>
     */
    private static function fadedBand(array $points, string $color, float $from, float $to): array
    {
        [$below, $inside, $above] = self::split($points, $from, $to);
        $bands = [];
        foreach ([[$below, false], [$inside, true], [$above, false]] as [$part, $evaluated]) {
            if (\count($part) > 1) {
                $bands[] = new Band($part, $color.($evaluated ? self::BAND_FILL : self::BAND_FILL_FADED), $color.self::FADED);
            }
        }

        return $bands;
    }

    /**
     * Points below $from, from $from to $to, and above $to Hz; the outer parts share their edge point with the
     * middle so the drawing has no gap.
     *
     * @template T of array{0: float}
     *
     * @param list<T> $points first element log10(Hz), ascending
     *
     * @return array{list<T>, list<T>, list<T>}
     */
    private static function split(array $points, float $from, float $to): array
    {
        [$low, $high] = [log10($from) - 1e-9, log10($to) + 1e-9];
        $below = array_values(array_filter($points, static fn (array $p): bool => $p[0] < $low));
        $inside = array_values(array_filter($points, static fn (array $p): bool => $p[0] >= $low && $p[0] <= $high));
        $above = array_values(array_filter($points, static fn (array $p): bool => $p[0] > $high));
        if ([] !== $inside) {
            if ([] !== $below) {
                $below[] = $inside[0];
            }
            if ([] !== $above) {
                array_unshift($above, $inside[\count($inside) - 1]);
            }
        }

        return [$below, $inside, $above];
    }

    /**
     * Plain average of each value with every value within half of 1/$perOctave octave of it, for dB differences
     * such as a spread or a deviation, where a power average would weight the large ones.
     *
     * @param list<array{float, float}> $points as [log10(Hz), value]
     *
     * @return list<array{float, float}>
     */
    public static function averaged(array $points, int $perOctave = 12): array
    {
        $half = log10(2) / (2 * $perOctave) + 1e-9;
        $averaged = [];
        foreach ($points as [$x]) {
            $window = array_column(array_filter($points, static fn (array $p): bool => abs($p[0] - $x) <= $half), 1);
            $averaged[] = [$x, array_sum($window) / \count($window)];
        }

        return $averaged;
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
     * Mean ± one sample standard deviation per point over several lines on one x grid.
     *
     * @param list<list<array{float, float}>> $lines points as [x, value], same x in every line
     *
     * @return list<array{float, float, float, float}> [x, mean − sd, mean + sd, mean]
     */
    public static function deviation(array $lines): array
    {
        $band = [];
        foreach ($lines[0] ?? [] as $i => [$x]) {
            [$mean, $sd] = self::meanAndSigma(array_map(static fn (array $line): float => $line[$i][1], $lines));
            $band[] = [$x, $mean - $sd, $mean + $sd, $mean];
        }

        return $band;
    }

    /**
     * The coherence ± its random error after Bendat & Piersol (Random Data): the normalised error of an
     * estimate from $segments averaged segments is √2 (1 − γ²) / (|γ| √n), so the absolute error is γ² times that.
     * Clipped to 0 to 1; without segments or coherence the band spans the whole range.
     *
     * @return array{float, float} low and high edge
     */
    public static function coherenceBand(float $coherence, int $segments): array
    {
        if ($segments < 1 || $coherence <= 0.0) {
            return [0.0, 1.0];
        }
        $error = $coherence * M_SQRT2 * (1.0 - $coherence) / (sqrt($coherence) * sqrt($segments));

        return [max(0.0, $coherence - $error), min(1.0, $coherence + $error)];
    }

    /**
     * Mean and sample standard deviation s (n − 1), s 0 for a single value.
     *
     * @param non-empty-list<float> $values
     *
     * @return array{float, float}
     */
    public static function meanAndSigma(array $values): array
    {
        $n = \count($values);
        $mean = array_sum($values) / $n;
        if (1 === $n) {
            return [$mean, 0.0];
        }
        $squares = array_sum(array_map(static fn (float $v): float => ($v - $mean) ** 2, $values));

        return [$mean, sqrt($squares / ($n - 1))];
    }

    /**
     * Half width of the 95 % prediction band of one more value, t · s · √(1 + 1/n), with t from T95 for n − 1
     * degrees of freedom; null for fewer than two values.
     *
     * @param list<float> $values
     */
    public static function predictionHalfWidth(array $values): ?float
    {
        $n = \count($values);
        if ($n < 2) {
            return null;
        }
        [, $s] = self::meanAndSigma($values);

        return (self::T95[$n - 1] ?? self::T95[9]) * $s * sqrt(1 + 1 / $n);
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
            $parts[] = \sprintf('Out2 is farther from the mic, %+.0f samples', $this->geometryOffset);
        }
        foreach ($this->offsets as $prefix => $offset) {
            if (null !== $offset) {
                $parts[] = \sprintf('%s-* takes %+.0f samples', $prefix, $offset);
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
            [$mean, $sigma] = self::meanAndSigma($values);
            $level = $y - 0.3;
            $lines[] = new Line([[$mean - $sigma, $level], [$mean + $sigma, $level]], size: 3, color: $color);
            foreach ([$mean - $sigma, $mean + $sigma] as $end) {
                $lines[] = new Line([[$end, $level - 0.07], [$end, $level + 0.07]], size: 2, color: $color);
            }
            $dots = [];
            foreach ($values as $k => $value) {
                $dots[] = new Point($value, $y + 0.05 + (\count($values) > 1 ? ($k / (\count($values) - 1) - 0.5) * 0.24 : 0.0), $color, 6);
            }
            $lines[] = new Line($dots, size: 0);
            array_push($series, ...$values);
            array_push($ends, $mean - $sigma, $mean + $sigma);
        }
        $all = [...$series, ...$ends];
        [$low, $high, $steps] = self::niceRange(min($all) - 2, max($all) + 2);
        $step = ($high - $low) / $steps;
        $ticks = array_map(static fn (int $i): float => $low + $i * $step, range(0, $steps));
        $label = fn (float $y): string => abs($y - round($y)) > 0.01 ? '' : ($names[$count - 1 - (int) round($y)] ?? '');

        return (new Chart(
            width: self::WIDTH,
            height: 110 + 70 * $count,
            background: null,
            color: 'currentColor',
            fontSize: 13,
            fontFamily: 'Inter, sans-serif',
            grid: new Grid(lines: 2 * $count),
            yAxis: new YAxis(minValue: -0.5, maxValue: $count - 0.5, labelMargin: 60, formatter: $label),
            xAxis: new XAxis(data: $ticks, title: \sprintf('%s: Out2 later than predicted, samples (48 = 1 ms)', ucfirst($measure)), minValue: $low, maxValue: $high, annotations: [new XAxisLineAnnotation(x: 0.0, color: self::MARK, size: 1, dash: '4 4', labelBackgroundColor: 'none')], formatter: fn (float $v): string => SessionReport::number($v)),
            series: [new Lines($lines)],
            bottomMargin: 55,
        ))->render();
    }

    /**
     * Dashed vertical lines at both edges of the evaluated range.
     *
     * @return list<XAxisLineAnnotation>
     */
    private static function rangeMarks(float $from, float $to): array
    {
        return array_map(
            static fn (float $hz): XAxisLineAnnotation => new XAxisLineAnnotation(x: log10($hz), color: self::MARK, size: 1, dash: '6 3', labelBackgroundColor: 'none'),
            [$from, $to],
        );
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
     * A frequency chart, unrendered, so its plot edges can be read after render().
     *
     * @param list<Line>                $lines        points as [log10(Hz), value]
     * @param list<XAxisLineAnnotation> $annotations
     * @param list<YAxisLineAnnotation> $yAnnotations
     * @param list<Band>                $bands        drawn under the lines
     */
    private static function frequencyPlot(array $lines, string $unit, array $annotations = [], ?float $min = null, ?float $max = null, array $yAnnotations = [], int $height = self::HEIGHT, int $steps = 5, array $bands = [], float $fromHz = self::PLOT_FROM_HZ, float $toHz = self::PLOT_TO_HZ): Chart
    {
        [$from, $to] = [log10($fromHz), log10($toHz)];
        $values = array_merge(...array_map(static fn (Line $l): array => $l->yPoints(), $lines));
        foreach ($bands as $band) {
            array_push($values, $band->minValue(), $band->maxValue());
        }
        if ([] === $values) {
            $values = [0.0];
        }
        if (null === $min || null === $max) {
            [$min, $max, $steps] = self::niceRange(min($values) - 0.2, max($values) + 0.2);
        }
        $ticks = array_values(array_filter(
            array_map('log10', $toHz / $fromHz > 10 ? [20, 50, 100, 200, 500, 1000, 2000, 4000, 8000, 16000] : [1000, 1500, 2000, 2500, 3000, 4000, 5000, 6000, 8000]),
            static fn (float $x): bool => $x >= $from - 1e-9 && $x <= $to + 1e-9,
        ));

        return self::chart(
            new XAxis(data: $ticks, title: 'Hz', minValue: $from, maxValue: $to, annotations: $annotations, formatter: fn (float $x): string => SessionReport::hz($x)),
            new YAxis(title: $unit, minValue: $min, maxValue: $max, characterSize: 8, annotations: $yAnnotations, formatter: fn (float $v): string => SessionReport::number($v)),
            [...$bands, new Lines($lines)],
            $steps,
            $height,
        );
    }

    /**
     * $upper with a zoom chart of its evaluated range FROM_HZ to TO_HZ under it, the y range fitted to what is drawn
     * there, in one SVG. Two dashed zoom lines run from FROM_HZ and TO_HZ on the lower edge of the upper plot to the
     * upper corners of the lower plot.
     *
     * @param list<Line>                $lines       points as [log10(Hz), value], inside the band
     * @param list<Band>                $bands
     * @param list<XAxisLineAnnotation> $annotations
     */
    private static function zoomChart(Chart $upper, array $lines, array $bands, array $annotations = [], string $unit = 'dB', float $fromHz = self::FROM_HZ, float $toHz = self::TO_HZ, ?float $min = null, ?float $max = null): string
    {
        $clipped = [];
        foreach ($bands as $band) {
            [, $inside] = self::split($band->points, $fromHz, $toHz);
            if (\count($inside) > 1) {
                $clipped[] = new Band($inside, $band->fill, $band->stroke, $band->size);
            }
        }
        $lines = array_map(static fn (Line $line): Line => new Line(self::split(array_values(array_map(static fn (Point|array $p): array => \is_array($p) ? $p : [$p->x, $p->y], $line->points)), $fromHz, $toHz)[1], size: $line->size, color: $line->color, curve: $line->curve), $lines);
        $lower = self::frequencyPlot($lines, $unit, $annotations, $min, $max, height: self::SMALL_HEIGHT, bands: $clipped, fromHz: $fromHz, toHz: $toHz);
        // Margins are final only after render(), which widens the left one for the y labels.
        [$upperSvg, $lowerSvg] = [$upper->render(), $lower->render()];
        $offset = self::HEIGHT;
        $links = '';
        foreach ([[$fromHz, $lower->left()], [$toHz, $lower->right()]] as [$hz, $to]) {
            $links .= \sprintf(
                '<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1" stroke-dasharray="4 4"/>',
                $upper->xFor(log10($hz)),
                $upper->bottom(),
                $to,
                $offset + $lower->top(),
                self::MARK,
            );
        }

        return \sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%2$d" height="%3$d" viewBox="0 0 %2$d %3$d">%1$s<g transform="translate(0 %4$d)">%5$s</g>%6$s</svg>',
            self::inner($upperSvg),
            self::WIDTH,
            $offset + self::SMALL_HEIGHT,
            $offset,
            self::inner($lowerSvg),
            $links,
        );
    }

    /**
     * The content of a rendered chart without its root svg element, to nest it without the page's svg rules.
     */
    private static function inner(string $svg): string
    {
        return (string) preg_replace(['/^\s*<svg\b[^>]*>/', '/<\/svg>\s*$/'], '', $svg);
    }

    /**
     * @param list<string>      $names  one x position per take
     * @param list<list<Point>> $series dots, drawn without a line
     * @param list<Band>        $bands  drawn under the dots and kept inside the y range
     */
    private static function takeChart(array $names, array $series, string $unit, array $bands = []): string
    {
        $values = array_merge(...array_map(static fn (array $points): array => array_map(static fn (Point $p): float => $p->y, $points), $series));
        foreach ($bands as $band) {
            array_push($values, $band->minValue(), $band->maxValue());
        }
        if ([] === $values) {
            $values = [0.0];
        }
        [$low, $high, $steps] = self::niceRange(min($values) - 2, max($values) + 2);
        $label = function (float $x) use ($names): string {
            return $names[(int) round($x)] ?? '';
        };

        return self::render(
            new XAxis(data: array_map('floatval', array_keys($names)), title: 'take', minValue: -0.5, maxValue: \count($names) - 0.5, formatter: $label, fontSize: 11),
            new YAxis(title: $unit, minValue: $low, maxValue: $high, characterSize: 8, formatter: fn (float $v): string => SessionReport::number($v)),
            [...$bands, new Lines(array_map(static fn (array $points): Line => new Line($points, size: 0), array_filter($series)))],
            $steps,
        );
    }

    /**
     * @param list<Serie> $series
     * @param int         $steps  grid lines, which are also the y labels
     */
    private static function render(XAxis $x, YAxis $y, array $series, int $steps, int $height = self::HEIGHT): string
    {
        return self::chart($x, $y, $series, $steps, $height)->render();
    }

    /**
     * @param list<Serie> $series
     */
    private static function chart(XAxis $x, YAxis $y, array $series, int $steps, int $height = self::HEIGHT): Chart
    {
        return new Chart(
            width: self::WIDTH,
            height: $height,
            background: null,
            color: 'currentColor',
            fontSize: 13,
            fontFamily: 'Inter, sans-serif',
            grid: new Grid(lines: $steps),
            yAxis: $y,
            xAxis: $x,
            series: $series,
            bottomMargin: 55,
        );
    }

    /**
     * The range around $low to $high in steps of 1, 2 or 5 times a power of ten, about GRID_LINES of them.
     *
     * @return array{float, float, int} from, to, number of steps
     */
    private static function niceRange(float $low, float $high): array
    {
        $raw = max(1e-9, ($high - $low) / self::GRID_LINES);
        $power = 10 ** floor(log10($raw));
        $step = 10 * $power;
        foreach ([1, 2, 5] as $factor) {
            if ($factor * $power >= $raw) {
                $step = $factor * $power;
                break;
            }
        }
        $from = floor($low / $step) * $step;
        $to = ceil($high / $step) * $step;

        return [$from, $to, max(1, (int) round(($to - $from) / $step))];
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
