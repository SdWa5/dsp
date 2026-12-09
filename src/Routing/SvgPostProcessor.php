<?php

namespace App\Routing;

/**
 * Finishes an SVG from `dot -Tsvg`: a comment with the hash of the DOT it came from, so a test can tell a stale
 * SVG without Graphviz, and dark-mode colors that apply also when the page shows the SVG as an image.
 */
final class SvgPostProcessor
{
    private const DARK = '<style>@media (prefers-color-scheme: dark){text{fill:#e6e6e6}'
        .'path[stroke="black"],polygon[stroke="black"]{stroke:#bbb}polygon[fill="black"]{fill:#bbb}}</style>';

    public static function stamp(string $dot): string
    {
        return '<!-- dot sha256 '.hash('sha256', $dot).' -->';
    }

    public function finish(string $svg, string $dot): string
    {
        $start = strpos($svg, '<svg');
        $end = false === $start ? false : strpos($svg, '>', $start);
        if (false === $end) {
            throw new \InvalidArgumentException('Not an SVG: no <svg> element.');
        }

        return substr($svg, 0, $end + 1)."\n".self::stamp($dot)."\n".self::DARK.substr($svg, $end + 1);
    }
}
