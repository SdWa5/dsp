<?php

declare(strict_types=1);

namespace App\Tests\Docs;

use App\Docs\PageHead;
use PHPUnit\Framework\TestCase;

final class PageHeadTest extends TestCase
{
    public function testWritesTitleAndDescription(): void
    {
        self::assertSame(
            "<head>\n<title>Wiring of the SdWa5 sound system</title>\n"
            ."<meta name=\"description\" content=\"Every cable from the mixer to the boxes, mainly at the processors and amplifiers.\">\n<style></style></head>",
            PageHead::apply("<head>\n<title>Wiring</title>\n<style></style></head>", 'wiring.html'),
        );
    }

    public function testReplacesAnEarlierHead(): void
    {
        $old = "<title>Hall</title>\n<meta name=\"description\" content=\"Old.\">\n<meta name=\"robots\" content=\"noindex, nofollow\">\n<style></style>";
        $written = PageHead::apply($old, 'hall-rig.html');

        self::assertSame(1, substr_count($written, 'name="description"'));
        self::assertSame(1, substr_count($written, '<meta name="robots" content="noindex">'));
        self::assertStringNotContainsString('nofollow', $written);
        self::assertStringEndsWith("\n<style></style>", $written);
        self::assertSame($written, PageHead::apply($written, 'hall-rig.html'));
    }

    public function testLeavesUnknownPagesAndSvgTitlesAlone(): void
    {
        $html = "<title>Page</title>\n<svg><title>Box</title></svg>";

        self::assertSame($html, PageHead::apply($html, 'other.html'));
        self::assertStringEndsWith("\n<svg><title>Box</title></svg>", PageHead::apply($html, 'wiring.html'));
    }

    public function testEveryCommittedPageHasItsHead(): void
    {
        $files = glob(\dirname(__DIR__, 2).'/docs/*.html') ?: [];
        self::assertEqualsCanonicalizing(array_map(basename(...), $files), array_keys(PageHead::PAGES));

        $hidden = [];
        foreach ($files as $file) {
            $html = (string) file_get_contents($file);
            $page = basename($file);
            self::assertTrue(PageHead::apply($html, $page) === $html, "$page is stale; run bin/console sdwa5-dsp:number-docs");
            if (str_contains($html, '<meta name="robots" content="noindex">')) {
                $hidden[] = $page;
            }
        }
        self::assertSame(['hall-rig.html', 'hall-sessions.html', 'home-rig.html', 'home-sessions.html'], $hidden);
    }

    public function testTitlesAndDescriptionsFitASearchResult(): void
    {
        self::assertCount(\count(PageHead::PAGES), array_unique(array_column(PageHead::PAGES, 0)));
        foreach (PageHead::PAGES as $page => [$title, $description]) {
            self::assertLessThanOrEqual(60, mb_strlen($title), $page);
            self::assertLessThanOrEqual(160, mb_strlen($description), $page);
        }
    }
}
