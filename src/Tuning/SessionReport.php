<?php

namespace App\Tuning;

use App\Measurement\Excitation;
use App\Tuning\Report\AlignSection;
use App\Tuning\Report\ArrivalsSection;
use App\Tuning\Report\CrossoverSection;
use App\Tuning\Report\CutSection;
use App\Tuning\Report\MicChannelsSection;
use App\Tuning\Report\NotebookSpeakersSection;
use App\Tuning\Report\RepeatabilitySection;
use App\Tuning\Report\ReportSection;
use App\Tuning\Report\Sections;
use App\Tuning\Report\SessionTakes;
use App\Tuning\Report\SpeakerComparisonSection;
use App\Tuning\Report\SpeakerMicMatrixSection;
use App\Tuning\Report\TwoWaySection;
use App\Tuning\Report\VerifySection;

/**
 * Charts for the home measurements, from the take fixtures and verification cases of one or more directories.
 *
 * Each section is a chart as SVG with a caption naming its pass mark, or null with a note when its takes are
 * missing, and a legend of its marks (kind line, faded, dash, dot or range) that the page draws above the chart. The
 * numbers stay in docs/measurements.md; this only draws them. Frequency axes are log10(Hz), because
 * the chart library has no log axis.
 *
 * Each chart section is a ReportSection in App\\Tuning\\Report, listed in SECTIONS in page order; a new
 * section is a new class there, one entry in that list and one in CHAPTERS. A section whose result runs over several
 * lines adds a short verdict for the results table.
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

    /** @var list<class-string<ReportSection>> the chart sections in page order, before noise and context */
    private const SECTIONS = [
        RepeatabilitySection::class,
        CutSection::class,
        ArrivalsSection::class,
        TwoWaySection::class,
        AlignSection::class,
        VerifySection::class,
        MicChannelsSection::class,
        NotebookSpeakersSection::class,
        SpeakerMicMatrixSection::class,
        SpeakerComparisonSection::class,
        CrossoverSection::class,
    ];

    /** The chapters in page order: id, title, text and the ids of their sections */
    private const CHAPTERS = [
        ['chapter-results', 'Results', 'What each test showed. A case that failed stays in the table.', []],
        ['chapter-rig', 'Rig checks', 'Whether the rig repeats and which mic can judge.', ['repeatability', 'cut', 'mic-channels', 'noise']],
        ['chapter-alignment', 'Alignment', 'When the two boxes arrive and whether a planted error is found and fixed.', ['arrivals', 'two-way', 'align', 'verify', 'crossover']],
        ['chapter-speakers', 'Speakers and mics compared', 'The Bose pair, the notebook speakers and the two mics side by side.', ['notebook-speakers', 'speaker-mic-matrix', 'speaker-comparison']],
        ['chapter-context', 'Take context', 'Fans, temperature and load during the takes.', ['context']],
    ];

    private SessionTakes $takes;

    /**
     * @param list<string> $dirs fixture directories, as SessionTakes reads them
     *
     * @throws \InvalidArgumentException when a directory holds no take JSON
     */
    public function __construct(array $dirs)
    {
        $this->takes = new SessionTakes($dirs);
    }

    /**
     * @return list<array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>, verdict?: string}>
     */
    public function sections(): array
    {
        return [
            ...array_map(fn (string $section): array => (new $section())->build($this->takes), self::SECTIONS),
            SessionNoise::section($this->takes->takes),
            SessionContext::section($this->takes->contexts),
        ];
    }

    /**
     * The sections as the page shows them: in the order of the chapters, each with its chapter, and without those
     * whose takes the directories do not hold.
     *
     * @return list<array{id: string, chapter: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>, verdict?: string}>
     */
    public function pageSections(): array
    {
        $sections = array_column($this->sections(), null, 'id');
        $page = [];
        foreach (self::CHAPTERS as [$chapter, , , $ids]) {
            foreach ($ids as $id) {
                if (isset($sections[$id]) && 1 !== preg_match('/^No .+ takes in these directories\.$/', $sections[$id]['note'] ?? '')) {
                    $page[] = ['chapter' => $chapter] + $sections[$id];
                }
            }
        }

        return $page;
    }

    /**
     * The chapters by id, as their heading, one sentence and, for the results, a table with one row per section
     * that has a result.
     *
     * @return array<string, array{title: string, text: string, table: array{head: list<string>, rows: list<array{id: string, cells: list<string>}>}|null}>
     */
    public function chapters(): array
    {
        $rows = [];
        foreach ($this->pageSections() as $section) {
            $result = $section['verdict'] ?? $section['result'];
            if (null !== $result) {
                $rows[] = ['id' => $section['id'], 'cells' => [$section['title'], $result]];
            }
        }
        $chapters = [];
        foreach (self::CHAPTERS as [$id, $title, $text]) {
            $chapters[$id] = ['title' => $title, 'text' => $text, 'table' => 'chapter-results' === $id ? ['head' => ['Test', 'Result'], 'rows' => $rows] : null];
        }

        return $chapters;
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
        foreach ($this->takes->takes as $name => $take) {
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
     * The shot's |H| from $from to $to Hz, smoothed to 1/$perOctave octave; see Sections::smoothed().
     *
     * @param array<string, mixed> $shot take shot with points [Hz, dB, phase°, γ²] and transfer bands
     *
     * @return list<array{float, float}> points as [log10(Hz), dB]
     */
    public static function smoothed(array $shot, int $perOctave = 12, float $from = self::FROM_HZ, float $to = self::TO_HZ): array
    {
        return Sections::smoothed($shot, $perOctave, $from, $to);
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
