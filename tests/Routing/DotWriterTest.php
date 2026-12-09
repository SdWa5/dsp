<?php

namespace App\Tests\Routing;

use App\Routing\DotWriter;
use App\Routing\Frame;
use App\Routing\Link;
use App\Routing\Node;
use App\Routing\Rig;
use PHPUnit\Framework\TestCase;

/**
 * DotWriter: ports and constraints by link direction, frames as clusters, escaping and a stable output.
 */
final class DotWriterTest extends TestCase
{
    public function testForwardLinkRunsEastToWest(): void
    {
        self::assertStringContainsString('"a" -> "b" [tailport=e, headport=w, label=<Out1>];', self::dot());
    }

    public function testLinkBackKeepsTheColumns(): void
    {
        self::assertStringContainsString('"b" -> "a" [constraint=false, tailport=w, headport=e];', self::dot());
    }

    public function testLinkInsideOneColumnPutsItsLabelBeside(): void
    {
        self::assertStringContainsString('"b" -> "c" [xlabel=<OUT5<BR/>OUT6>];', self::dot());
    }

    public function testControlLinkToAFrameEndsAtItsBorderAndIsDashed(): void
    {
        self::assertStringContainsString('"a" -> "b" [lhead="cluster_dev", tailport=e, headport=w, label=<USB>, style=dashed];', self::dot());
    }

    public function testFramesAreClustersWithTheirStyle(): void
    {
        $dot = self::dot();

        self::assertStringContainsString('subgraph "cluster_dev" {', $dot);
        self::assertStringContainsString('label=<<I>Dev &amp; Co</I>>; color="#888888"', $dot);
    }

    public function testInFrameOrderChainIsReversedForDot(): void
    {
        self::assertStringContainsString('"c" -> "b" [style=invis];', self::dot());
    }

    public function testOutputIsStable(): void
    {
        self::assertSame(self::dot(), self::dot());
    }

    private static function dot(): string
    {
        $rig = new Rig('Test', ['Left', 'Right'], ['dev' => new Frame('dev', 'Dev & Co', null, 'Right')], [
            'a' => new Node('a', 'A', 'Left'),
            'b' => new Node('b', 'B', 'Right', 'dev'),
            'c' => new Node('c', 'C', 'Right', 'dev'),
        ], [
            new Link('a', 'b', 'Out1'),
            new Link('b', 'a'),
            new Link('b', 'c', "OUT5\nOUT6"),
            new Link('a', 'dev', 'USB', Link::CONTROL),
        ]);

        return (new DotWriter())->write($rig);
    }
}
