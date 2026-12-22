<?php

declare(strict_types=1);

namespace App\Tests\Docs;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Links between the committed docs pages: every relative href and src points at a file, every fragment into a page at
 * an id there, and the anchors that other pages, notes and logs use stay.
 */
final class DocsLinksTest extends TestCase
{
    private const ANCHORS = [
        'hall-sessions.html' => ['stack-parts', 'stack-parts-groups', 'stack-parts-wizard', 'delays', 'delays-pair-loss', 'delays-top-loss', 'resolution-check', 'param-checks'],
        'home-sessions.html' => ['two-way', 'context'],
        'hall-rig.html' => ['stack', 'stack-view'],
        'routing.html' => ['krampustek-2026-12-19'],
        'measurements.html' => ['output-gain-at-compressor-ratio-110', 'home-laptop-rig-2026-12-08', 'field-measurement-2026-11-27-and-28', 'setup'],
    ];

    /** @var array<string, array<string, true>> ids per page */
    private static array $ids = [];

    #[DataProvider('pages')]
    public function testLinksPointAtFilesAndIds(string $page): void
    {
        preg_match_all('/\s(?:href|src)="([^"]*)"/', self::html($page), $matches);
        self::assertNotSame([], $matches[1]);

        $broken = [];
        foreach (array_unique($matches[1]) as $link) {
            $link = html_entity_decode($link);
            if (1 === preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $link)) {
                continue;
            }

            [$path, $id] = [...explode('#', $link, 2), ''];
            $target = '' === $path ? $page : rawurldecode($path);
            if (!file_exists(self::docs($target))) {
                $broken[] = "$link: no such file";
            } elseif ('' !== $id && 1 === preg_match('/^[a-z0-9-]+\.html$/', $target) && !isset(self::ids($target)[rawurldecode($id)])) {
                $broken[] = "$link: no such id";
            }
        }

        self::assertSame([], $broken, $page);
    }

    /**
     * On a phone docs.css shows each row of a .stack table as a card, which needs the column name of every cell:
     * written by the generator, or set by the script of the hand-drawn pages.
     */
    #[DataProvider('pages')]
    public function testCellsOfStackTablesNameTheirColumn(string $page): void
    {
        $html = self::html($page);
        if (str_contains($html, 'c.dataset.l=')) {
            self::assertStringContainsString('<table class="stack"', $html);

            return;
        }
        preg_match_all('/<table class="stack[^>]*>.*?<\/table>/s', $html, $tables);

        self::assertDoesNotMatchRegularExpression('/<td(?![^>]*(data-l|colspan)=)/', implode('', $tables[0]), $page);
    }

    public function testAnchorsInUseStay(): void
    {
        foreach (self::ANCHORS as $page => $anchors) {
            self::assertSame([], array_diff($anchors, array_map(strval(...), array_keys(self::ids($page)))), $page);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        foreach (glob(self::docs('*.html')) ?: [] as $file) {
            yield basename($file) => [basename($file)];
        }
    }

    /**
     * @return array<string, true>
     */
    private static function ids(string $page): array
    {
        if (!isset(self::$ids[$page])) {
            preg_match_all('/\sid="([^"]+)"/', self::html($page), $matches);
            self::$ids[$page] = array_fill_keys($matches[1], true);
        }

        return self::$ids[$page];
    }

    private static function html(string $page): string
    {
        return (string) file_get_contents(self::docs($page));
    }

    private static function docs(string $file): string
    {
        return \dirname(__DIR__, 2).'/docs/'.$file;
    }
}
