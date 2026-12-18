<?php

namespace App\Tuning\Report\Hall;

use App\Measurement\Calibration;
use App\Measurement\Response;
use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;

/**
 * The groups of the stack alone and together in one chart per mic, measured on the stands of the hall wizard, and the stack
 * before and after the wizard: the take sets that stand for the show base, side by side.
 *
 * Each curve is the mean of a set's repeats (HallTakes::setTransfer()), calibrated per mic like the levels of the
 * Delays section: the transfer of a take is not, because `measure --cal` corrects its level bands only, so this
 * section subtracts the calibration file each take names, log-interpolated at the band centre. It claims no take:
 * the sets keep their own sections with their scatter bands.
 */
final class StackPartsSection implements HallSection
{
    /** The preset pair whose 8x8 dump equals the state of stack-wiz-aligned (sha256 of 8x8-wizard-aligned.bin) */
    public const SHOW_BASE = '2026-12-18-hall-tuned';

    /**
     * The parts by role, in drawing order: the set, its label, its colour on every chart of the stack (the order of
     * the stack view's paths, so SKRAM and Flexy keep their colours there), and the 8x8 output of
     * HallDelays::settings() whose before state the set was taken in, null for a set taken in the show base.
     */
    public const PARTS = [
        'skram' => ['set' => 'skram-both-wiz', 'label' => 'SKRAM alone', 'color' => HallCharts::SERIES[0], 'before' => 'OUT3'],
        'flexy' => ['set' => 'flexy-both-wiz', 'label' => 'Flexy alone', 'color' => HallCharts::SERIES[1], 'before' => 'OUT4'],
        'tops' => ['set' => 'tops-eq-wiz', 'label' => 'tops alone', 'color' => HallCharts::SERIES[2], 'before' => 'OUT5/OUT6'],
        'stack' => ['set' => 'stack-wiz-aligned', 'label' => 'stack', 'color' => HallCharts::SERIES[6], 'before' => null],
    ];

    /** The stack measured in the show state before the wizard, on the same stands */
    public const BEFORE = ['set' => 'stack-raw-again', 'label' => 'stack before the wizard', 'color' => SessionCharts::MARK];

    /** Panel ids, for links from the overview page */
    public const GROUPS = 'stack-parts-groups';
    public const WIZARD = 'stack-parts-wizard';

    /** @var array<string, Response> calibration curves by file */
    private array $curves = [];

    /**
     * @param string $root directory the take's calibration paths are relative to, the project directory
     */
    public function __construct(private readonly ?HallDelays $delays, private readonly string $root)
    {
    }

    public function claims(string $name): bool
    {
        return false;
    }

    public function build(HallTakes $takes): array
    {
        $section = Sections::section(
            'stack-parts',
            'Groups alone and the stack, measured',
            \sprintf('SKRAM, Flexy and the tops each alone and the stack together at each mic%s, and the stack before and after the wizard. Each panel has its own legend and reading.%s', self::day($takes), null === $takes->hires ? '' : ' '.HallHires::READING),
            'Per mic the transfer of the take against input 6, which records the reference output (Out7) straight from the 8x8, as in the sections of each set: third-octave bands, per band the mean dB of the set\'s takes. Calibrated: a band minus the calibration file the take names for its input (the mic-match file of take 0), log-interpolated at the band centre, as tools/hall/delays.py does for the Delays levels; measure --cal corrected only the level bands, not the transfer. Faded where γ² is below 0.5. The scatter of each set is in its own section.',
        );
        $sets = $takes->sets();
        $missing = array_values(array_filter(
            [...array_column(self::PARTS, 'set'), self::BEFORE['set']],
            static fn (string $set): bool => !isset($sets[$set]),
        ));
        if ([] !== $missing) {
            return [...$section, 'note' => \sprintf('No takes of %s in these directories.', implode(', ', $missing))];
        }
        $mics = self::mics($this->delays);
        $groups = $wizard = [];
        foreach ($mics as $input => $mic) {
            $lines = [];
            foreach (self::PARTS as $part) {
                array_push($lines, ...$this->lines($takes, $sets[$part['set']], $part['set'], $input, $part['color']));
            }
            $groups[] = SessionCharts::frequencyPlot($lines, $mic['name'].' dB', height: SessionCharts::SMALL_HEIGHT);
            $wizard[] = SessionCharts::frequencyPlot([
                ...$this->lines($takes, $sets[self::BEFORE['set']], self::BEFORE['set'], $input, self::BEFORE['color']),
                ...$this->lines($takes, $sets[self::PARTS['stack']['set']], self::PARTS['stack']['set'], $input, self::PARTS['stack']['color']),
            ], $mic['name'].' dB', height: SessionCharts::SMALL_HEIGHT);
        }
        $names = array_merge(...array_map(static fn (string $set): array => $sets[$set], [...array_column(self::PARTS, 'set'), self::BEFORE['set']]));
        $clipped = 0;
        foreach ($names as $name) {
            foreach (array_keys($mics) as $input) {
                $clipped += $takes->levels($name, $input)['clipped'] ?? 0;
            }
        }
        $faded = Sections::key(SessionCharts::MARK.SessionCharts::FADED, 'γ² below 0.5');

        return [
            ...$section,
            'result' => \sprintf(
                'Measured: %s, %d takes; %s.',
                implode(', ', array_map(static fn (string $set): string => \sprintf('%s (%d)', $set, \count($sets[$set])), [...array_column(self::PARTS, 'set'), self::BEFORE['set']])),
                \count($names),
                0 === $clipped ? 'no mic clips' : $clipped.' clipped samples at the mics',
            ),
            'panels' => [
                [
                    'id' => self::GROUPS,
                    'title' => 'Groups alone and the stack, per mic',
                    'svg' => SessionCharts::stack(...$groups),
                    'read' => \sprintf(
                        'All four curves measured: %s. %s %s Mics: %s.',
                        $this->played($takes, $sets, array_column(self::PARTS, 'set')),
                        $this->calibrated($takes, $sets, array_keys($mics)),
                        $this->state(),
                        implode('; ', array_map(static fn (array $m): string => '' === $m['spot'] ? $m['name'] : $m['name'].' '.$m['spot'], $mics)),
                    ).(null === $takes->hires ? '' : ' '.HallHires::READING),
                    'legend' => [
                        ...array_map(static fn (array $p): array => Sections::key($p['color'], \sprintf('%s (%s)', $p['label'], $p['set'])), array_values(self::PARTS)),
                        $faded,
                    ],
                ],
                [
                    'id' => self::WIZARD,
                    'title' => 'The stack before and after the wizard, per mic',
                    'svg' => SessionCharts::stack(...$wizard),
                    'read' => \sprintf(
                        'Both curves measured on the same stands: %s. Before: the 8x8 show state from before the wizard. After: the show base %s. %s',
                        $this->played($takes, $sets, [self::BEFORE['set'], self::PARTS['stack']['set']]),
                        self::SHOW_BASE,
                        $this->calibrated($takes, $sets, array_keys($mics)),
                    ).(null === $takes->hires ? '' : ' '.HallHires::READING),
                    'legend' => [
                        Sections::key(self::BEFORE['color'], \sprintf('%s (%s)', self::BEFORE['label'], self::BEFORE['set'])),
                        Sections::key(self::PARTS['stack']['color'], \sprintf('stack after the wizard, show base (%s)', self::PARTS['stack']['set'])),
                        $faded,
                    ],
                ],
            ],
            'list' => $takes->logFor($names),
            'takes' => $names,
        ];
    }

    /**
     * @param list<string> $members
     *
     * @return list<\Maantje\Charts\Line\Line>
     */
    private function lines(HallTakes $takes, array $members, string $set, int $input, string $color): array
    {
        $series = HallCharts::transferSeries($this->transfer($takes, $members, $input), $takes->hires?->bands($set, $input) ?? [], $color);

        return HallCharts::withDots($series['curve'], $color, $series['dots']);
    }

    /**
     * " on 18.12.": the day of the stack set's first take, as its time stamp gives it, or nothing.
     */
    private static function day(HallTakes $takes): string
    {
        $first = $takes->sets()[self::PARTS['stack']['set']][0] ?? null;
        $time = null === $first ? null : ($takes->takes[$first]['time'] ?? null);
        if (!\is_string($time)) {
            return '';
        }
        try {
            return ' on '.(new \DateTimeImmutable($time))->format('d.m.');
        } catch (\Exception) {
            return '';
        }
    }

    /**
     * The mics by input: names and spots from the delays file, the hall rig's input names without one.
     *
     * @return array<int, array{name: string, spot: string}>
     */
    public static function mics(?HallDelays $delays): array
    {
        if (null === $delays) {
            return array_map(static fn (string $name): array => ['name' => $name, 'spot' => ''], HallTakes::MICS);
        }
        $mics = [];
        foreach ($delays->mics() as $mic) {
            $mics[$mic['input']] = ['name' => $mic['name'], 'spot' => '('.$mic['spot'].')'];
        }

        return $mics;
    }

    /**
     * The calibrated transfer of one input over the takes of a set.
     *
     * @param list<string> $members
     *
     * @return list<array{hz: float, label: string, db: float, sd: float, coherence: float, n: int}>
     *
     * @throws \UnexpectedValueException when the takes of the set name different calibration files
     */
    public function transfer(HallTakes $takes, array $members, int $input): array
    {
        $files = array_values(array_unique(array_map(static fn (string $name): string => $takes->calibration($name, $input) ?? '', $members)));
        if (\count($files) > 1) {
            throw new \UnexpectedValueException(\sprintf('The takes %s name different calibration files for input %d.', implode(', ', $members), $input));
        }
        $bands = $takes->setTransfer($members, $input);
        if ('' === ($files[0] ?? '')) {
            return $bands;
        }
        $curve = $this->curve($files[0]);

        return array_map(static fn (array $band): array => ['db' => $band['db'] - $curve->at($band['hz'])] + $band, $bands);
    }

    private function curve(string $file): Response
    {
        return $this->curves[$file] ??= Calibration::read(str_starts_with($file, '/') ? $file : $this->root.'/'.$file);
    }

    /**
     * What the sets played, from their first take: "skram-both-wiz Out3, …, pink noise at −20 dB, 3 × 20 s each".
     *
     * @param array<string, list<string>> $sets
     * @param list<string>                $names set names
     */
    private function played(HallTakes $takes, array $sets, array $names): string
    {
        $parts = $signals = $trims = $runs = [];
        foreach ($names as $set) {
            $first = $sets[$set][0];
            $take = $takes->takes[$first];
            $outputs = array_values(array_diff($take['played'] ?? [], [$take['reference'] ?? null]));
            $parts[] = $set.' '.self::outputs($outputs);
            $signals[strtolower((string) ($take['signal'] ?? 'unknown signal'))] = true;
            $trims[HallCharts::db($takes->trim($first), 0)] = true;
            $runs[\sprintf('%d × %d s', \count($sets[$set]), (int) ($take['seconds'] ?? 0))] = true;
        }

        return \sprintf(
            '%s, %s at %s dB, %s each',
            implode(', ', $parts),
            implode(' or ', array_keys($signals)),
            implode(' or ', array_keys($trims)),
            implode(' or ', array_keys($runs)),
        );
    }

    /**
     * Out3, Out5+Out6 or Out3–Out6 for consecutive outputs.
     *
     * @param list<string> $outputs such as Out3
     */
    public static function outputs(array $outputs): string
    {
        $numbers = array_map(static fn (string $o): int => (int) preg_replace('/\D/', '', $o), $outputs);
        if (\count($numbers) > 2 && $numbers === range($numbers[0], $numbers[0] + \count($numbers) - 1)) {
            return $outputs[0].'–'.$outputs[\count($outputs) - 1];
        }

        return implode('+', $outputs);
    }

    /**
     * Which calibration file corrects which mic, from the takes.
     *
     * @param array<string, list<string>> $sets
     * @param list<int>                   $inputs
     */
    private function calibrated(HallTakes $takes, array $sets, array $inputs): string
    {
        $mics = self::mics($this->delays);
        $files = [];
        foreach ($inputs as $input) {
            $file = $takes->calibration($sets[self::PARTS['stack']['set']][0], $input);
            if (null !== $file) {
                $files[] = \sprintf('%s minus %s', $mics[$input]['name'], $file);
            }
        }

        return [] === $files ? 'Not calibrated: the takes name no calibration file.' : 'Calibrated: '.implode(', ', $files).'.';
    }

    /**
     * How the sets taken before a later wizard step differ from the show base, from the delays file's settings.
     */
    private function state(): string
    {
        $stack = self::PARTS['stack']['set'];
        if (null === $this->delays) {
            return \sprintf('%s was taken in the show base %s; the other sets are taken before later wizard steps, see the log rows under Method.', $stack, self::SHOW_BASE);
        }
        $settings = [];
        foreach ($this->delays->settings() as $row) {
            $settings[$row['output']] = $row;
        }
        $differences = [];
        foreach (self::PARTS as $part) {
            $row = null === $part['before'] ? null : ($settings[$part['before']] ?? null);
            if (null === $row) {
                continue;
            }
            $changes = [];
            if ($row['delay_before'] !== $row['delay_after']) {
                $changes[] = \sprintf('%s delay %d samples (show base %d)', $row['output'], $row['delay_before'], $row['delay_after']);
            }
            if ($row['polarity_before'] !== $row['polarity_after']) {
                $changes[] = \sprintf('%s polarity %s (show base %s)', $row['output'], $row['polarity_before'], $row['polarity_after']);
            }
            if ([] !== $changes) {
                $differences[] = $part['set'].': '.implode(', ', $changes);
            }
        }

        return \sprintf(
            '%s was taken in the show base %s. %s A delay or a polarity changes how the groups add, not the level of a group alone, so the alone curves hold for the show base too.',
            $stack,
            self::SHOW_BASE,
            [] === $differences ? 'The other sets differ from it in no delay or polarity.' : 'The other sets differ from it only in a delay or a polarity: '.implode('; ', $differences).'.',
        );
    }
}
