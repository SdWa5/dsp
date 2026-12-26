<?php

declare(strict_types=1);

namespace App\Tests\Docs;

use App\Docs\PageMenu;
use PHPUnit\Framework\TestCase;

final class PageMenuTest extends TestCase
{
    private const PAGE = "<html>\n<body class=\"sdwa5-rig\" lang=\"en\">\n<section class=\"band top\"><h1>Wiring</h1></section>\n</body>";

    public function testWritesTheMenuAndTheWayBackBehindTheBodyTag(): void
    {
        $html = PageMenu::apply(self::PAGE, 'wiring.html');

        self::assertStringStartsWith("<html>\n<body class=\"sdwa5-rig\" lang=\"en\">\n<nav class=\"side\"", $html);
        self::assertStringContainsString('<li><a href="wiring.html" aria-current="page">Wiring</a></li>', $html);
        self::assertSame(1, substr_count($html, 'aria-current'));
        self::assertStringEndsWith(
            '<nav class="trail" aria-label="You are here"><a href="../">Docs</a> › <a href="overview.html">Our sound system</a></nav>'
            ."\n<section class=\"band top\"><h1>Wiring</h1></section>\n</body>",
            $html,
        );
    }

    public function testReplacesAnEarlierMenu(): void
    {
        $html = PageMenu::apply(self::PAGE, 'wiring.html');

        self::assertSame($html, PageMenu::apply($html, 'wiring.html'));
        self::assertSame($html, PageMenu::apply(PageMenu::apply(self::PAGE, 'stack.html'), 'wiring.html'));
    }

    public function testTheOverviewIsOneStepBelowAllDocs(): void
    {
        self::assertStringContainsString(
            '<nav class="trail" aria-label="You are here"><a href="../">Docs</a></nav>',
            PageMenu::apply(self::PAGE, 'overview.html'),
        );
    }

    public function testLeavesUnknownPagesAlone(): void
    {
        self::assertSame(self::PAGE, PageMenu::apply(self::PAGE, 'other.html'));
    }

    /**
     * A page that no group names, or that was written without a run of sdwa5-dsp:number-docs, fails here.
     */
    public function testEveryCommittedPageHasItsMenu(): void
    {
        $files = glob(\dirname(__DIR__, 2).'/docs/*.html') ?: [];
        self::assertNotSame([], $files);

        foreach ($files as $file) {
            $html = (string) file_get_contents($file);
            $page = basename($file);
            self::assertSame(1, substr_count($html, '<nav class="side"'), "$page has no menu");
            self::assertTrue(PageMenu::apply($html, $page) === $html, "$page is stale; run bin/console sdwa5-dsp:number-docs");
        }
    }
}
