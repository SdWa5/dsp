<?php

declare(strict_types=1);

namespace App\Tests\Docs;

use App\Docs\Numbering;
use PHPUnit\Framework\TestCase;

final class NumberingTest extends TestCase
{
    public function testNumbersSectionsPanelsAndFigures(): void
    {
        $html = '<h1>Page</h1><h2 id="a">A</h2><h3>B</h3><h4 class="x">C</h4><h4>D</h4><h3>E</h3><h4>F</h4><h2>G</h2><h3>H</h3>'
            .'<figcaption>one</figcaption><details class="diagram" open="" id="v"><summary>View</summary></details><figcaption>two</figcaption>';

        self::assertSame(
            '<h1>Page</h1><h2 id="a"><span class="num">1</span> A</h2><h3><span class="num">1.1</span> B</h3>'
            .'<h4 class="x"><span class="num">1.1.1</span> C</h4><h4><span class="num">1.1.2</span> D</h4>'
            .'<h3><span class="num">1.2</span> E</h3><h4><span class="num">1.2.1</span> F</h4>'
            .'<h2><span class="num">2</span> G</h2><h3><span class="num">2.1</span> H</h3>'
            .'<figcaption><span class="num">Fig. 1</span> one</figcaption>'
            .'<details class="diagram" open="" id="v"><summary><span class="num">Fig. 2</span> View</summary></details>'
            .'<figcaption><span class="num">Fig. 3</span> two</figcaption>',
            Numbering::number($html),
        );
    }

    public function testReplacesEarlierNumbers(): void
    {
        $moved = '<h2><span class="num">7</span> A</h2><h2>New</h2><figcaption><span class="num">Fig. 9</span> x</figcaption>';
        $numbered = Numbering::number($moved);

        self::assertSame('<h2><span class="num">1</span> A</h2><h2><span class="num">2</span> New</h2><figcaption><span class="num">Fig. 1</span> x</figcaption>', $numbered);
        self::assertSame($numbered, Numbering::number($numbered));
    }

    public function testLeavesOtherTagsAlone(): void
    {
        $html = '<header>x</header><details class="section"><summary>y</summary></details><td class="num">3</td><hr>';

        self::assertSame($html, Numbering::number($html));
    }

    /**
     * A page edited or generated without a run of sdwa5-dsp:number-docs fails here.
     */
    public function testCommittedPagesAreNumbered(): void
    {
        $pages = glob(\dirname(__DIR__, 2).'/docs/*.html') ?: [];
        self::assertNotSame([], $pages);
        foreach ($pages as $page) {
            $html = (string) file_get_contents($page);
            self::assertTrue(Numbering::number($html) === $html, basename($page).' is stale; run bin/console sdwa5-dsp:number-docs');
            self::assertDoesNotMatchRegularExpression('~<span class="num">([\d.]+\.)?0[.<]~', $html, basename($page).' has a heading without its parent level');
        }
    }
}
