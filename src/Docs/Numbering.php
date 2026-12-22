<?php

declare(strict_types=1);

namespace App\Docs;

/**
 * Writes the numbers of sections and figures into a docs page: h2 "1", h3 "1.2", h4 "1.2.3", and "Fig. 4" for every
 * figcaption and every folded routing diagram, counted per page.
 *
 * The numbers are text, not CSS counters, because Firefox does not advance a counter inside a closed <details>, and
 * the folded pages keep most of their headings and figures there.
 */
final class Numbering
{
    private const LEVELS = ['h2' => 0, 'h3' => 1, 'h4' => 2];

    private const NUMBERED = '~<(h2|h3|h4|figcaption)\b[^>]*>|<details class="diagram"[^>]*><summary>~';

    /**
     * The page with fresh numbers; numbers it already carries are replaced, so a second run changes nothing.
     */
    public static function number(string $html): string
    {
        $plain = (string) preg_replace('~<span class="num">[^<]*</span> ~', '', $html);
        $counts = [0, 0, 0];
        $figures = 0;

        return (string) preg_replace_callback(self::NUMBERED, static function (array $match) use (&$counts, &$figures): string {
            $level = self::LEVELS[$match[1] ?? ''] ?? null;
            if (null === $level) {
                $number = 'Fig. '.++$figures;
            } else {
                ++$counts[$level];
                $path = \array_slice($counts, 0, $level + 1);
                $counts = array_pad($path, \count(self::LEVELS), 0);
                $number = implode('.', $path);
            }

            return $match[0].'<span class="num">'.$number.'</span> ';
        }, $plain);
    }
}
