<?php

namespace App\Tuning;

use App\Tuning\Report\Hall\DelaysSection;
use App\Tuning\Report\Hall\StackPartsSection;

/**
 * The overview page: the event wizard in the order of docs/event-runbook.md ("Event wizard"), per step what it does
 * and when it is skipped, and at most the one chart that shows its result in the hall.
 *
 * It draws nothing itself: the measured charts are panels of the built Hall sessions sections, found by their id,
 * and the filter chart is the stack view's magnitude of the show base (StackCharts). Each chart links to the
 * section or tab it comes from; a panel that is missing leaves its step without a chart and says so.
 */
final class HallOverview
{
    public const TITLE = 'Overview';
    public const PAGE = 'overview.html';

    /**
     * The steps in runbook order: title, text, and the chart as a panel id of Hall sessions, 'stack' for the stack
     * view, or null for none.
     */
    private const STEPS = [
        ['Mic match', 'Three takes with the capsules of M1, M2 and M3 side by side; mic-match writes the calibration files of M2 and M3 onto M1, and every later step and every measured chart here uses them. Never skipped.', null],
        ['Preset pair', 'The 8x8 and the DCX2496 get the show base %base%, which holds what the hall wizard found for the boxes and the stack. The chart is the electrical response of its settings per output.', 'stack'],
        ['tune start and tune check', 'The wizard starts with the three mics and their calibration files. check plays every output alone: listen that only its box plays. With the stack built as in the hall its polarity column is no reason to flip anything, because the polarities and delays come from measured sums; when the mics disagree it refuses, so run it once more or go on.', null],
        ['EQ per group: skipped with the stack as in the hall', 'With the stack built as in the hall, the EQ of each group is already in the show base. Only with the printed HF horns on the tops, measure the tops alone and run eq tops again, with its bands below the tops\' DCX high-pass set to 0 dB. The chart shows each group alone and the stack, as the hall heard them.', StackPartsSection::GROUPS],
        ['align and phase of the subs: skipped with the stack as in the hall', 'SKRAM\'s delay and Flexy\'s polarity in the show base come from the sum loss of the sub pair. align between the two sub groups refused in the hall, because its short transfer windows read the far mic as incoherent; run it only when the stack changes, and read every mic\'s polarity before apply.', DelaysSection::PAIR_LOSS],
        ['Tops delay: skipped with the stack as in the hall', 'The tops\' delay in the show base comes from the sum loss of subs and tops around the crossover, with the direct sound gated from the room.', DelaysSection::TOP_LOSS],
        ['Sub level by hand', 'Judged with music, not with level, which moves only its second group while SKRAM and Flexy are two. Both subs move by the same amount. The subs against the tops at each mic are in the chart of step %groups%.', null],
        ['Room EQ (system)', 'The last tuning step, over the whole stack and after the sub level; before it, system spends a band on the subs\' excess.', null],
        ['verify', 'verify names its step, such as tune verify system, and counts only with real levels on all three mics. The chart is the stack before and after the hall wizard, both measured on the same stands; after is the show base.', StackPartsSection::WIZARD],
        ['Store', 'The state after the wizard goes into a new preset pair, as files/presets/README.md describes.', null],
    ];

    /**
     * @param list<array{id: string, title: string, panels?: list<array{id?: string, title: string, svg: string, read?: string, legend?: list<array{color: string, label: string, kind: string}>, table?: array{head: list<string>, rows: list<list<string>>}}>}> $sections the built Hall sessions sections, in page order
     * @param array{legend: list<array{color: string, label: string, kind: string}>, magnitude: string, phase: string}|null                                                                                                                                       $stack    StackCharts::charts() of the show base, null without it
     * @param string                                                                                                                                                                                                                                              $base     name of the show base preset pair
     */
    public function __construct(
        private readonly array $sections,
        private readonly ?array $stack,
        private readonly string $base,
    ) {
    }

    /**
     * @return list<array{title: string, text: string, chart: array{title: string, svg: string, read: string, legend: list<array{color: string, label: string, kind: string}>, href: string, link: string}|null, note: string|null}>
     */
    public function steps(): array
    {
        // The step whose chart shows the groups, which a later step names.
        $groups = array_search(StackPartsSection::GROUPS, array_column(self::STEPS, 2), true);
        $steps = [];
        foreach (self::STEPS as [$title, $text, $chart]) {
            $text = strtr($text, ['%base%' => $this->base, '%groups%' => (string) ((int) $groups + 1)]);
            $built = null === $chart ? null : ('stack' === $chart ? $this->stackChart() : $this->panel($chart));
            $steps[] = [
                'title' => $title,
                'text' => $text,
                'chart' => $built,
                'note' => null !== $chart && null === $built ? 'Its chart is missing: the data behind it was not found when the page was written.' : $this->note($chart),
            ];
        }

        return $steps;
    }

    /**
     * A warning when the measured charts stand for another show base than the stack chart shows.
     */
    private function note(?string $chart): ?string
    {
        if ('stack' !== $chart || StackPartsSection::SHOW_BASE === $this->base) {
            return null;
        }

        return \sprintf('The measured charts stand for %s, not for %s.', StackPartsSection::SHOW_BASE, $this->base);
    }

    /**
     * @return array{title: string, svg: string, read: string, legend: list<array{color: string, label: string, kind: string}>, href: string, link: string}|null
     */
    private function stackChart(): ?array
    {
        if (null === $this->stack) {
            return null;
        }

        return [
            'title' => 'Filters of every output, '.$this->base,
            'svg' => $this->stack['magnitude'],
            'read' => 'Computed from the preset pair\'s settings (8x8 dump and DCX state) with the gains: no box, driver, room or limiter. The phase and the settings of each group are on the Settings tab.',
            'legend' => $this->stack['legend'],
            'href' => 'stack.html',
            'link' => 'Settings',
        ];
    }

    /**
     * A panel of Hall sessions by id, with the link to it.
     *
     * @return array{title: string, svg: string, read: string, legend: list<array{color: string, label: string, kind: string}>, href: string, link: string}|null
     */
    private function panel(string $id): ?array
    {
        foreach ($this->sections as $index => $section) {
            foreach ($section['panels'] ?? [] as $panel) {
                if ($id === ($panel['id'] ?? null)) {
                    return [
                        'title' => $panel['title'],
                        'svg' => $panel['svg'],
                        'read' => $panel['read'] ?? '',
                        'legend' => $panel['legend'] ?? [],
                        'href' => HallReport::PAGE.'#'.$id,
                        'link' => \sprintf('%s, section %d. %s', HallReport::TITLE, $index + 1, $section['title']),
                    ];
                }
            }
        }

        return null;
    }
}
