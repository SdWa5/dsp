<?php

namespace App\Tests\Routing;

use App\Routing\Collapse;
use App\Routing\Frame;
use App\Routing\Link;
use App\Routing\Node;
use App\Routing\Rig;
use PHPUnit\Framework\TestCase;

/**
 * Collapse on a rig with two nested frames: a (top) holds x and frame b, b holds y and z, o stands outside.
 */
final class CollapseTest extends TestCase
{
    public function testViewsGoFromFullToEachDepth(): void
    {
        self::assertSame(['full', 'overview', 'level-1'], array_keys(Collapse::views(self::rig())));
    }

    public function testRigWithoutFramesHasOnlyTheFullView(): void
    {
        $rig = new Rig('Flat', ['A'], [], ['o' => new Node('o', 'O', 'A')], []);

        self::assertSame(['full'], array_keys(Collapse::views($rig)));
    }

    public function testLevelZeroKeepsTheTopFrameWithAStubPerColumn(): void
    {
        $view = Collapse::view(self::rig(), 0);

        self::assertSame(['a'], array_keys($view->frames));
        self::assertEquals([
            'o' => new Node('o', 'O', 'A'),
            'a: C' => new Node('a: C', '', 'C', 'a', true),
            'a: B' => new Node('a: B', '', 'B', 'a', true),
        ], $view->nodes);
        self::assertEquals([new Link('o', 'a: C', 'L'), new Link('o', 'a: B', 'L'), new Link('a: B', 'o')], $view->links);
    }

    public function testLevelOneCollapsesTheInnerFrame(): void
    {
        $view = Collapse::view(self::rig(), 1);

        self::assertSame(['a', 'b'], array_keys($view->frames));
        self::assertSame(['o', 'x', 'b: B', 'b: C'], array_keys($view->nodes));
        self::assertSame('b', $view->nodes['b: B']->frame);
        self::assertEquals([new Link('o', 'x', 'L'), new Link('o', 'b: B', 'L'), new Link('b: C', 'o')], $view->links);
    }

    public function testFrameInOneColumnBecomesOneBox(): void
    {
        $rig = new Rig('One', ['A', 'B'], ['f' => new Frame('f', 'F', null, 'B')], [
            'o' => new Node('o', 'O', 'A'),
            'p' => new Node('p', 'P', 'B', 'f'),
        ], [new Link('o', 'f', 'USB')]);
        $view = Collapse::view($rig, 0);

        self::assertSame([], $view->frames);
        self::assertEquals(['o' => new Node('o', 'O', 'A'), 'f' => new Node('f', 'F', 'B')], $view->nodes);
        self::assertEquals([new Link('o', 'f', 'USB')], $view->links);
    }

    public function testLinkToTheFrameItselfGoesToTheColumnOfTheFrame(): void
    {
        $rig = self::rig();
        $rig = new Rig($rig->title, $rig->columns, $rig->frames, $rig->nodes, [new Link('o', 'a'), new Link('o', 'b')]);

        self::assertEquals([new Link('o', 'a: C'), new Link('o', 'a: B')], Collapse::view($rig, 0)->links);
    }

    public function testLinkToAFrameWithoutABoxInItsColumnGoesToItsFirstBox(): void
    {
        $rig = new Rig('Entry', ['A', 'B', 'C'], ['f' => new Frame('f', 'F', null, 'A')], [
            'o' => new Node('o', 'O', 'A'),
            'p' => new Node('p', 'P', 'C', 'f'),
            'q' => new Node('q', 'Q', 'B', 'f'),
        ], [new Link('o', 'f')]);

        self::assertEquals([new Link('o', 'f: C')], Collapse::view($rig, 0)->links);
    }

    public function testCollapsedKrampustekFramesReachAcrossTheirColumns(): void
    {
        $dot = (string) file_get_contents(\dirname(__DIR__, 2).'/docs/routing/krampustek-overview.dot');

        self::assertStringContainsString('"sdwa5: Computer" -> "sdwa5: Source" -> "sdwa5: System processor"'
            .' -> "sdwa5: AD/DA converter" -> "sdwa5: Amplifier" -> "sdwa5: Mic"'
            .' -> "sdwa5: Speaker crossover" -> "sdwa5: Transducer" [style=invis', $dot);
        self::assertStringContainsString('"sepp: Amplifier" -> "sepp: Transducer" [style=invis', $dot);
        self::assertStringContainsString('"djmix" -> "psl: Processor" [lhead="cluster_psl"', $dot);
        self::assertStringContainsString('"room" -> "sdwa5: Mic" [lhead="cluster_sdwa5"', $dot);
        self::assertStringContainsString('"psl: Processor" -> "sdwa5: System processor" [ltail="cluster_psl", lhead="cluster_sdwa5"', $dot);
    }

    public function testDeepestLevelChangesNothing(): void
    {
        $rig = self::rig();

        self::assertEquals($rig, Collapse::view($rig, 2));
    }

    public function testMergedLinksWithDifferentLabelsLoseTheLabel(): void
    {
        $rig = new Rig('Merge', ['A', 'B'], ['f' => new Frame('f', 'F', null, 'B')], [
            'o' => new Node('o', 'O', 'A'),
            'p' => new Node('p', 'P', 'B', 'f'),
            'q' => new Node('q', 'Q', 'B', 'f'),
        ], [new Link('o', 'p', 'Out1'), new Link('o', 'q', 'Out2'), new Link('o', 'q', 'USB', Link::CONTROL)]);

        self::assertEquals([new Link('o', 'f'), new Link('o', 'f', 'USB', Link::CONTROL)], Collapse::view($rig, 0)->links);
    }

    private static function rig(): Rig
    {
        return new Rig('Nested', ['A', 'B', 'C'], [
            'a' => new Frame('a', 'Frame A', null, 'C'),
            'b' => new Frame('b', 'Frame B', 'a', 'B'),
        ], [
            'o' => new Node('o', 'O', 'A'),
            'x' => new Node('x', 'X', 'C', 'a'),
            'y' => new Node('y', 'Y', 'B', 'b'),
            'z' => new Node('z', 'Z', 'C', 'b'),
        ], [
            new Link('o', 'x', 'L'),
            new Link('o', 'y', 'L'),
            new Link('y', 'z'),
            new Link('z', 'o'),
        ]);
    }
}
