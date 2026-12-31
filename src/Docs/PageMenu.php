<?php

declare(strict_types=1);

namespace App\Docs;

/**
 * Writes the menu beside a docs page and the way back to all docs, the frame of the other pages at sdwa5.org/docs/.
 *
 * The templates and the pages drawn by hand have neither, and this class puts both right behind the body tag. A new
 * page joins the menu here and nowhere else.
 */
final class PageMenu
{
    /**
     * Name of a group: file names of its pages with the names the menu shows. The pages about the whole system belong
     * to no group.
     */
    private const GROUPS = [
        '' => [
            'overview.html' => 'Overview',
            'method.html' => 'Scientific method',
        ],
        'Before an event' => [
            'event-runbook.html' => 'Runbook',
            'wiring.html' => 'Wiring',
            'routing.html' => 'Routing',
            'stack.html' => 'Settings',
        ],
        'Krampustek' => [
            'krampustek-rig.html' => 'Rig',
            'krampustek-sessions.html' => 'Measurements',
        ],
        'Hall' => [
            'hall-rig.html' => 'Rig',
            'hall-sessions.html' => 'Measurements',
        ],
        'Home and bench' => [
            'home-rig.html' => 'Home rig',
            'home-sessions.html' => 'Home measurements',
            'measurements.html' => 'Bench measurements',
        ],
    ];

    private const PLACE = '~(<body class="sdwa5-rig"[^>]*>\n)(?:<nav class="side".*?</nav>\n<nav class="trail".*?</nav>\n)?~s';

    /**
     * The page with its menu; a menu written earlier is replaced, so a second run changes nothing. A page that is in no
     * group stays as it is.
     *
     * @param string $page file name, such as "wiring.html"
     */
    public static function apply(string $html, string $page): string
    {
        if (!isset(array_merge(...array_values(self::GROUPS))[$page])) {
            return $html;
        }

        return preg_replace_callback(
            self::PLACE,
            static fn (array $match): string => $match[1].self::menu($page).self::wayBack($page),
            $html,
            1,
        ) ?? throw new \RuntimeException(\sprintf('Cannot write the menu of %s.', $page));
    }

    private static function menu(string $current): string
    {
        $items = '';
        foreach (self::GROUPS as $group => $pages) {
            $links = '';
            foreach ($pages as $file => $name) {
                $mark = $file === $current ? ' aria-current="page"' : '';
                $links .= "<li><a href=\"$file\"$mark>$name</a></li>\n";
            }
            $items .= '' === $group ? $links : "<li><span class=\"group\">$group</span>\n<ul>\n$links</ul></li>\n";
        }

        return <<<HTML
            <nav class="side" aria-label="Our sound system">
            <details>
            <summary>Our sound system</summary>
            <ul>
            $items</ul>
            </details>
            </nav>

            HTML;
    }

    private static function wayBack(string $current): string
    {
        $above = 'overview.html' === $current ? '' : ' › <a href="overview.html">Our sound system</a>';

        return "<nav class=\"trail\" aria-label=\"You are here\"><a href=\"../\">Docs</a>$above</nav>\n";
    }
}
