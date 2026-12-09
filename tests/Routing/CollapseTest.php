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

    public function testLevelZeroCollapsesTheTopFrame(): void
    {
        $view = Collapse::view(self::rig(), 0);

        self::assertSame([], $view->frames);
        self::assertSame(['o', 'a'], array_keys($view->nodes));
        self::assertSame('C', $view->nodes['a']->column);
        self::assertSame('Frame A', $view->nodes['a']->label);
        self::assertEquals([new Link('o', 'a', 'L'), new Link('a', 'o')], $view->links);
    }

    public function testLevelOneCollapsesTheInnerFrame(): void
    {
        $view = Collapse::view(self::rig(), 1);

        self::assertSame(['a'], array_keys($view->frames));
        self::assertSame(['o', 'x', 'b'], array_keys($view->nodes));
        self::assertSame('a', $view->nodes['b']->frame);
        self::assertEquals([new Link('o', 'x', 'L'), new Link('o', 'b', 'L'), new Link('b', 'o')], $view->links);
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
