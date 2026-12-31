<?php

namespace App\Tuning;

use App\Tuning\Report\Hall\BenchSection;
use App\Tuning\Report\Hall\DelaysSection;
use App\Tuning\Report\Hall\DifferenceSection;
use App\Tuning\Report\Hall\FloorSection;
use App\Tuning\Report\Hall\GroupSection;
use App\Tuning\Report\Hall\HallCharts;
use App\Tuning\Report\Hall\HallDelays;
use App\Tuning\Report\Hall\HallHires;
use App\Tuning\Report\Hall\HallParamChecks;
use App\Tuning\Report\Hall\HallSection;
use App\Tuning\Report\Hall\HallSetNames;
use App\Tuning\Report\Hall\HallTakes;
use App\Tuning\Report\Hall\ParamChecksSection;
use App\Tuning\Report\Hall\ProbeSection;
use App\Tuning\Report\Hall\ResolutionSection;
use App\Tuning\Report\Hall\StackPartsSection;
use App\Tuning\Report\Hall\WaySection;
use App\Tuning\Report\Sections;

/**
 * Charts of the hall measurements, from the `measure` takes of one or more directories and the log of their
 * context.md.
 *
 * Every take lands in a section: the bench loopbacks, the noise floors, one section per box (SKRAM, Flexy, each
 * Tecnare), the probes, the comparisons Tecnare against Tecnare per way, box against box and raw against show, and the
 * delays of a delays-<date>.json beside the takes (DelaysSection), and the parameter checks of a
 * param-checks-<date>.json beside them (ParamChecksSection).
 * A set of repeats <set>-r1 … -rN that no section claims gets a section of its own, <set>-base beside <set>; a
 * single take no section claims goes to "Other takes", so a new kind of take gets plots by running the command
 * again. A set of repeats draws its mean with a ±1 SD band, and every chart with an evaluated range
 * (HallCharts::range()) its zoom. Every caption says when its takes are single takes without repeats, every section
 * what the notebook's fans did during its takes, and the last section lists the fans per take.
 *
 * The sections stand in chapters (CHAPTERS): the results first, then the boxes, the take sets and the checks.
 */
final class HallReport
{
    public const TITLE = 'Hall measurements';
    public const PAGE = 'hall-sessions.html';

    /** The chapters in page order: id, title, text, and the sections they hold; the rest goes to the checks */
    private const CHAPTERS = [
        ['chapter-results', 'Results', 'What the hall showed about the stack and its settings.', '/^(stack-parts|delays|param-checks)$/'],
        ['chapter-boxes', 'Single boxes', 'Each box alone on spot S, with the mics on the floor spots F1 to F3.', '/^(skram|flexy|box-against-box|raw-against-show|tecnare-.+)$/'],
        ['chapter-sets', 'Take sets', 'Several boxes together, every set repeated. "Show" is the state of the event filters before the hall wizard, "base" the same with the low-pass of OUT3 and OUT4 off.', '/^(set-.+|other)$/'],
        ['chapter-checks', 'Checks', 'Whether the measuring chain, the mics and the notebook can be trusted.', '/^(bench|floors|resolution-check|probes|fans)$/'],
    ];

    private HallTakes $takes;

    private ?HallDelays $delays;

    private ?HallParamChecks $checks;

    private string $root;

    /**
     * @param list<string> $dirs directories with measure take JSON, as HallTakes reads them
     * @param string|null  $root directory the takes' calibration paths are relative to, the working directory by
     *                           default
     *
     * @throws \InvalidArgumentException when a directory holds no measure take
     * @throws \UnexpectedValueException when a delays-*.json or param-checks-*.json there is not valid
     */
    public function __construct(array $dirs, ?string $root = null)
    {
        $this->takes = new HallTakes($dirs);
        $this->delays = HallDelays::find($dirs);
        $this->checks = HallParamChecks::find($dirs);
        $this->root = $root ?? (string) getcwd();
    }

    /**
     * @return list<array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{id?: string, title: string, svg: string, read?: string, legend?: list<array{color: string, label: string, kind: string}>, table?: array{head: list<string>, rows: list<list<string>>}}>, table?: array{head: list<string>, rows: list<list<string>>}, takes?: list<string>, about?: string, chapter?: string}>
     */
    public function sections(): array
    {
        $sections = $this->plan();
        $other = array_values(array_unique(array_map(HallTakes::set(...), array_filter(
            array_keys($this->takes->takes),
            fn (string $name): bool => [] === array_filter($sections, static fn (HallSection $s): bool => $s->claims($name)),
        ))));
        if ([] !== $other) {
            $sections[] = new GroupSection('other', 'Other takes', self::exactly($other), 'Takes that no section above draws yet.');
        }

        $built = array_map(fn (HallSection $section): array => $this->mark($section, self::about($section->build($this->takes))), $sections);
        $fans = $this->fans();
        if (null !== $fans) {
            $built[] = self::about($fans);
        }

        $pages = [];
        foreach ($built as $section) {
            $chapter = self::chapter($section['id']);
            // a result says more on a closed section than what it is about
            $about = 'chapter-results' === $chapter ? $section['result'] ?? $section['about'] ?? '' : $section['about'] ?? '';
            $pages[$chapter][] = ['chapter' => $chapter, 'about' => $about] + $section;
        }

        return array_merge(...array_map(static fn (array $chapter): array => $pages[$chapter[0]] ?? [], self::CHAPTERS));
    }

    /**
     * The chapter that holds a section.
     */
    private static function chapter(string $section): string
    {
        foreach (self::CHAPTERS as [$chapter, , , $sections]) {
            if (1 === preg_match($sections, $section)) {
                return $chapter;
            }
        }

        return 'chapter-checks';
    }

    /**
     * The chapters by id, as their heading, one sentence and, for the take sets, a table of the sets.
     *
     * @return array<string, array{title: string, text: string, table: array{head: list<string>, rows: list<array{id: string, cells: list<string>}>}|null}>
     */
    public function chapters(): array
    {
        $chapters = [];
        foreach (self::CHAPTERS as [$id, $title, $text]) {
            $chapters[$id] = ['title' => $title, 'text' => $text, 'table' => 'chapter-sets' === $id ? $this->setTable() : null];
        }

        return $chapters;
    }

    /**
     * How to read the charts, once for the whole page.
     *
     * @return list<string>
     */
    public function reading(): array
    {
        return [
            'Most sections have one panel per mic and one line per take, set or box. The upper chart is the level at the mic against the reference loopback, the lower chart the coherence γ², the share of what the mic hears that comes from the played signal.',
            'A section with an evaluated range has a second chart that zooms into it, linked by dashed lines.',
            'A line is bold where γ² reaches 0.5 and faded where the mic hears mostly room noise. With an evaluated range, it is faded outside that range too.',
            'Repeats are drawn as their mean with a ±1 SD band of the third octaves. A thin band means that the takes repeat.',
            'F1 to F3 are spots on the floor, P1 to P3 the stands; which mic stood where is on Hall rig.',
            ...(null === $this->takes->hires ? [] : [HallHires::READING]),
        ];
    }

    /**
     * One row per set of repeats on the page: its name in words, what it played, where the mics stood and the filters.
     *
     * @return array{head: list<string>, rows: list<array{id: string, cells: list<string>}>}
     */
    private function setTable(): array
    {
        $rows = [];
        foreach ($this->sections() as $section) {
            if (!str_starts_with($section['id'], 'set-')) {
                continue;
            }
            foreach (array_unique(array_map(HallTakes::set(...), $section['takes'] ?? [])) as $set) {
                $rows[] = ['id' => $section['id'], 'cells' => [
                    HallSetNames::title($set),
                    $this->played($set),
                    match ($this->takes->place($this->takes->sets()[$set][0])) {
                        'stands' => 'stands P1 to P3',
                        'take 0' => 'side by side',
                        default => 'floor spots F1 to F3',
                    },
                    HallSetNames::state($set) ?? '—',
                ]];
            }
        }

        return ['head' => ['Set', 'Played', 'Mics', 'Filter state'], 'rows' => $rows];
    }

    /**
     * One sentence on what the takes played, read from the take JSON.
     */
    public function setup(): string
    {
        $signals = $trims = $seconds = $settles = [];
        $silent = 0;
        foreach ($this->takes->takes as $name => $take) {
            if ('Analog Input' === ($take['signal'] ?? null)) {
                ++$silent;
                continue;
            }
            $signals[(string) ($take['signal'] ?? 'unknown signal')] = true;
            $seconds[(int) ($take['seconds'] ?? 0)] = true;
            $settles[SessionReport::number((float) ($take['settle'] ?? 0))] = true;
            $trim = $this->takes->trim($name);
            $trims[null === $trim ? 'none' : HallCharts::db($trim, 0)][] = $name;
        }
        uasort($trims, static fn (array $a, array $b): int => \count($b) <=> \count($a));
        $parts = [];
        foreach ($trims as $trim => $names) {
            $parts[] = 'none' === $trim
                ? \sprintf('%d untrimmed (bench)', \count($names))
                : \sprintf('%d at %s dB', \count($names), str_replace('-', '−', (string) $trim));
        }

        return \sprintf(
            "Every speaker take played the 8x8's %s on one output, the others muted, with Out7 as the reference into input 6; %s s recorded after %s s of tone. Trims: %s. %d %s recorded without a signal.",
            implode(' or ', array_keys($signals)),
            implode(' or ', array_keys($seconds)),
            implode(' or ', array_keys($settles)),
            implode(', ', $parts),
            $silent,
            1 === $silent ? 'take' : 'takes',
        );
    }

    /**
     * Gives a built section its one-line description for the folded page: its own, or the first sentence of its
     * reading.
     *
     * @param array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{id?: string, title: string, svg: string, read?: string, legend?: list<array{color: string, label: string, kind: string}>, table?: array{head: list<string>, rows: list<list<string>>}}>, table?: array{head: list<string>, rows: list<list<string>>}, takes?: list<string>, about?: string, chapter?: string} $built
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{id?: string, title: string, svg: string, read?: string, legend?: list<array{color: string, label: string, kind: string}>, table?: array{head: list<string>, rows: list<list<string>>}}>, table?: array{head: list<string>, rows: list<list<string>>}, takes?: list<string>, about?: string, chapter?: string}
     */
    public static function about(array $built): array
    {
        if (!isset($built['about'])) {
            $built['about'] = preg_split('/(?<=[.!?])\s+(?=[A-Z])/u', trim($built['read']), 2)[0] ?? '';
        }

        return $built;
    }

    /**
     * Adds the single-take mark to the caption and the fan note to a built section.
     *
     * @param array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{id?: string, title: string, svg: string, read?: string, legend?: list<array{color: string, label: string, kind: string}>, table?: array{head: list<string>, rows: list<list<string>>}}>, table?: array{head: list<string>, rows: list<list<string>>}, takes?: list<string>, about?: string, chapter?: string} $built
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{id?: string, title: string, svg: string, read?: string, legend?: list<array{color: string, label: string, kind: string}>, table?: array{head: list<string>, rows: list<list<string>>}}>, table?: array{head: list<string>, rows: list<list<string>>}, takes?: list<string>, about?: string, chapter?: string}
     */
    private function mark(HallSection $section, array $built): array
    {
        $names = $built['takes'] ?? [];
        if ([] === $names) {
            return $built;
        }
        $repeats = array_filter($names, static fn (string $name): bool => HallTakes::set($name) !== $name);
        if ([] === $repeats) {
            $built['read'] = rtrim($built['read']).' Single takes, no scatter band.';
        } elseif (\count($repeats) !== \count($names)) {
            $built['read'] = rtrim($built['read']).' Lines without a band are single takes.';
        }
        $fan = $this->fanNote($names, $section instanceof FloorSection || $section instanceof ProbeSection);
        if (null !== $fan) {
            $built['note'] = trim(($built['note'] ?? '').' '.$fan);
        }

        return $built;
    }

    /**
     * Whether the notebook's fans ran faster in these takes than in any silence take, and what that can change:
     * band levels, above 500 Hz most of all, hold fan noise no floor measured; a transfer only loses coherence.
     *
     * @param list<string> $names
     */
    private function fanNote(array $names, bool $levels): ?string
    {
        $quiet = $this->takes->quietFans();
        if (null === $quiet || [] === array_intersect($names, array_keys($this->takes->fans))) {
            return null;
        }
        $loud = $this->takes->loud($names);
        if ([] === $loud) {
            return \sprintf('Notebook fans no faster than in the silence takes, at most %.0f rpm.', $quiet);
        }

        return \sprintf(
            'Notebook fans faster than %.0f rpm, the fastest of any silence take, in %s. %s',
            $quiet,
            implode(', ', $loud),
            $levels
                ? 'No floor was recorded at that speed, so the fan noise in their band levels, above 500 Hz most of all, is not measured. Whether a probe is heard rests on γ², which noise unrelated to the played signal does not raise.'
                : 'Noise unrelated to the played signal only lowers γ² and fades bands; the results here use the bold bands.',
        );
    }

    /**
     * The take table of the fans: fan1 and fan2 min–max per take, null when no take has a thermal context.
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, about: string}|null
     */
    private function fans(): ?array
    {
        if ([] === $this->takes->fans) {
            return null;
        }
        $names = array_keys($this->takes->takes);
        $loud = $this->takes->loud($names);
        $quiet = $this->takes->quietFans();
        $section = Sections::section(
            'fans',
            'Notebook fans',
            '',
            'The notebook stood in the hall for the countdown chimes. Fan speeds from its thermal-log journal over each take\'s span and 10 s around it, merged into <take>.context.json by tune context.',
        );
        $list = [];
        foreach ($names as $name) {
            $fans = $this->takes->fanText($name);
            if (null !== $fans) {
                $list[] = \sprintf('%s: %s%s.', $name, $fans, \in_array($name, $loud, true) ? ', faster than any silence take' : '');
            }
        }
        $without = \count($names) - \count($list);
        if ($without > 0) {
            $list[] = \sprintf('%d %s no thermal context.', $without, 1 === $without ? 'take has' : 'takes have');
        }
        $result = null === $quiet
            ? 'No silence take with fan speeds to hold the takes against.'
            : \sprintf('%d of %d takes ran with the fans faster than %.0f rpm, the fastest of any silence take%s.', \count($loud), \count($names), $quiet, [] === $loud ? '' : ': '.implode(', ', $loud));

        return [...$section, 'about' => 'The notebook\'s fan speeds per take, against the fastest of any silence take.', 'result' => $result, 'list' => $list];
    }

    /**
     * The sections in page order. One per Tecnare found, so a fourth box gets its own.
     *
     * @return list<HallSection>
     */
    private function plan(): array
    {
        $tecnares = [];
        foreach (array_keys($this->takes->sets(WaySection::TAKES)) as $name) {
            if (1 !== preg_match(WaySection::TAKES, $name, $m)) {
                continue;
            }
            $tecnares[$m[1]] = '' !== ($m[2] ?? '') || ($tecnares[$m[1]] ?? false);
        }
        ksort($tecnares);

        $fixed = [
            new BenchSection(),
            new FloorSection(),
            new GroupSection('skram', 'SKRAM', '/^skram-\d+(-raw)?$/', 'The SKRAM subwoofers one at a time on spot S, through the show chain of their output and, as -raw, with its low-pass off.'),
            new GroupSection('flexy', 'Flexy', '/^flexy-\d+(-raw)?$/', 'The Flexy subwoofers one at a time on spot S, named by their box number, through the show chain and, as -raw, with its low-pass off.'),
            new DifferenceSection('box-against-box', 'Box against box', 'Each box against the first of its model, and the Flexy against the SKRAM.', static fn (HallTakes $t): array => DifferenceSection::family($t, 'flexy', '10', 'Flexy')
                + DifferenceSection::family($t, 'skram', '1', 'SKRAM')
                + (isset($t->takes['flexy-10'], $t->takes['skram-2']) ? ['Flexy 10 − SKRAM 2' => ['flexy-10', 'skram-2']] : []), HallCharts::SUB_BAND),
            new DifferenceSection('raw-against-show', 'Raw against show', 'The same box with the low-pass of its output off, against its show chain.', DifferenceSection::raw(...), HallCharts::SUB_BAND),
            new WaySection('hf'),
            new WaySection('lf'),
            new WaySection(''),
            ...array_map(
                static fn (string $n, bool $nohorn): GroupSection => new GroupSection(
                    'tecnare-'.$n,
                    'Tecnare '.$n.($nohorn ? ' (no horns)' : ''),
                    '/^tec-'.$n.'(-nohorn)?(-hf|-lf)?$/',
                    \sprintf('Tecnare %s on spot S: horn way alone (-hf), low way alone (-lf) and both.', $n),
                ),
                array_map('strval', array_keys($tecnares)),
                array_values($tecnares),
            ),
        ];

        return [...$fixed, ...$this->repeatSections($fixed), new StackPartsSection($this->delays, $this->root), new DelaysSection($this->delays), ...(null === $this->takes->hires ? [] : [new ResolutionSection()]), ...(null === $this->checks ? [] : [new ParamChecksSection($this->checks, $this->delays)]), new ProbeSection()];
    }

    /**
     * One section per set of repeats that no fixed section draws, a base set beside its show set: <set>-base and
     * <set> share the section <set>, in the order of their first take.
     *
     * @param list<HallSection> $fixed
     *
     * @return list<GroupSection>
     */
    private function repeatSections(array $fixed): array
    {
        $groups = [];
        foreach ($this->takes->sets() as $set => $names) {
            if ($set === $names[0]) {
                // a take without -r<n>
                continue;
            }
            if ([] !== array_filter($fixed, static fn (HallSection $s): bool => $s->claims($names[0]))) {
                continue;
            }
            $groups[preg_replace('/-base$/', '', $set) ?? $set][] = $set;
        }
        $sections = [];
        foreach ($groups as $show => $sets) {
            $paired = \count($sets) > 1;
            $sections[] = new GroupSection(
                'set-'.$show,
                HallSetNames::heading($show, $paired ? ': base and show' : ''),
                self::exactly($sets),
                $paired
                    ? \sprintf('With the event filters (show) beside %s-base, the same with the low-pass of 8x8 OUT3 and OUT4 off (base): %s.', $show, implode('; ', array_unique(array_map($this->played(...), $sets))))
                    : \sprintf('Played %s%s.', $this->played($show), null === HallSetNames::state($show) ? '' : '; filters: '.HallSetNames::state($show)),
            );
        }

        return $sections;
    }

    /**
     * What a set of repeats played, from its first take: "3 × 20 s pink noise on Out1–Out6 at −20 dB".
     */
    private function played(string $set): string
    {
        $names = $this->takes->sets()[$set] ?? [];
        $take = $this->takes->takes[$names[0] ?? ''] ?? [];
        $outputs = array_values(array_diff($take['played'] ?? [], [$take['reference'] ?? null]));

        return \sprintf(
            '%d × %d s %s on %s at %s dB',
            \count($names),
            (int) ($take['seconds'] ?? 0),
            strtolower((string) ($take['signal'] ?? 'unknown signal')),
            StackPartsSection::outputs($outputs),
            str_replace('-', '−', HallCharts::db($this->takes->trim($names[0] ?? ''), 0)),
        );
    }

    /**
     * A regex that matches exactly these names.
     *
     * @param list<string> $names
     */
    private static function exactly(array $names): string
    {
        return '/^('.implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), $names)).')$/';
    }
}
