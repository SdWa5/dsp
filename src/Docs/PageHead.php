<?php

declare(strict_types=1);

namespace App\Docs;

/**
 * Writes the title, the description and the mark for search engines into the head of a docs page.
 *
 * The pages are published at sdwa5.org/docs/dsp/ next to other docs, so their titles name the sound system. The
 * templates and the pages drawn by hand keep their short titles, and this class replaces them.
 */
final class PageHead
{
    /**
     * File name of the page: title, description, and whether search engines may list it.
     */
    public const PAGES = [
        'overview.html' => [
            'SdWa5 sound system: DSP settings, wiring and measurements',
            'SdWa5\'s sound system and its two processors, the t.racks DSP 8x8 and the Behringer DCX2496: how they are set, wired and tuned, and what was measured.',
            true,
        ],
        'method.html' => [
            'How SdWa5 measures: our scientific method',
            'How a question about our sound system becomes a setting: limits set first, three takes, a prediction, a control, and what we cannot show yet.',
            true,
        ],
        'event-runbook.html' => [
            'Event runbook of the SdWa5 sound system',
            'What to do with the rig at an event, in order: setup, restore of the show base, pre-event check, mics and event wizard.',
            true,
        ],
        'wiring.html' => [
            'Wiring of the SdWa5 sound system',
            'Every cable from the mixer to the boxes, mainly at the processors and amplifiers.',
            true,
        ],
        'routing.html' => [
            'Signal routing of the SdWa5 rigs',
            'The signal paths of the rigs SdWa5 measured with, as diagrams, and the inside of the t.racks DSP 8x8.',
            true,
        ],
        'stack.html' => [
            'DSP settings of the SdWa5 sound system',
            'Gain, polarity, delay, filters, EQ and limiters of every speaker group, as stored for the next event.',
            true,
        ],
        'measurements.html' => [
            'Speaker and DSP measurements by SdWa5',
            'What the t.racks DSP 8x8, the speakers and the rigs measured, with the commands behind each result.',
            true,
        ],
        'krampustek-rig.html' => [
            'The rig at Krampustek 2026',
            'The speaker stack and the room at Krampustek on 2026-12-19, drawn to scale, and where the three microphones stood.',
            true,
        ],
        'krampustek-sessions.html' => [
            'Measurements at Krampustek 2026',
            'What was measured at Krampustek on 2026-12-19, next to the takes from the hall.',
            true,
        ],
        'hall-rig.html' => [
            'Hall rig of SdWa5',
            'The boxes and the stack as they were measured in the hall in December 2026.',
            false,
        ],
        'hall-sessions.html' => [
            'Hall measurements of SdWa5',
            'Plots of the measurements in the hall in December 2026.',
            false,
        ],
        'home-rig.html' => [
            'Home rig of SdWa5',
            'The two speakers of the bench tests at home and the microphone positions.',
            false,
        ],
        'home-sessions.html' => [
            'Home measurements of SdWa5',
            'Plots of the bench tests with the two speakers at home.',
            false,
        ],
    ];

    /**
     * The page with its head from PAGES; a head written earlier is replaced, so a second run changes nothing. A page
     * without an entry stays as it is. Only the first title counts, because the drawings carry SVG titles further down.
     *
     * @param string $page file name, such as "wiring.html"
     */
    public static function apply(string $html, string $page): string
    {
        if (!isset(self::PAGES[$page])) {
            return $html;
        }

        [$title, $description, $listed] = self::PAGES[$page];
        $head = '<title>'.htmlspecialchars($title).'</title>'."\n"
            .'<meta name="description" content="'.htmlspecialchars($description).'">'
            .($listed ? '' : "\n".'<meta name="robots" content="noindex">');

        return preg_replace_callback(
            '~<title>[^<]*</title>(\n<meta name="description"[^>]*>)?(\n<meta name="robots"[^>]*>)?~',
            static fn (): string => $head,
            $html,
            1,
        ) ?? throw new \RuntimeException(\sprintf('Cannot write the title of %s.', $page));
    }
}
