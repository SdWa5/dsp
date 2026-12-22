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

    public function testLinkInsideOneColumnHasNoPorts(): void
    {
        self::assertStringContainsString('"b" -> "c" [label=<OUT5<BR/>OUT6>];', self::dot());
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

    public function testStubsAreInvisibleChainedAndClippedAtTheirFrame(): void
    {
        $dot = (new DotWriter())->write(new Rig('Span', ['Left', 'Right'], ['f' => new Frame('f', 'F', null, 'Left')], [
            'f: Right' => new Node('f: Right', '', 'Right', 'f', true),
            'f: Left' => new Node('f: Left', '', 'Left', 'f', true),
            'a' => new Node('a', 'A', 'Left'),
            'b' => new Node('b', 'B', 'Right'),
        ], [new Link('a', 'f: Right'), new Link('f: Left', 'b')]));

        self::assertStringContainsString('"f: Left" [label="", style=invis, width=0.2, height=0.2];', $dot);
        self::assertStringContainsString('"f: Left" -> "f: Right" [style=invis, weight=100];', $dot);
        self::assertStringContainsString('"a" -> "f: Right" [lhead="cluster_f", tailport=e, headport=w];', $dot);
        self::assertStringContainsString('"f: Left" -> "b" [ltail="cluster_f", tailport=e, headport=w];', $dot);
    }

    public function testLinkLabelsArePaddedOnRequest(): void
    {
        $rig = new Rig('Pad', ['A', 'B'], [], ['a' => new Node('a', 'A', 'A'), 'b' => new Node('b', 'B', 'B')], [new Link('a', 'b', "L\nR")]);

        self::assertStringContainsString('label=<L<BR/>R>]', (new DotWriter())->write($rig));
        self::assertStringContainsString('CELLPADDING="11"><TR><TD>L<BR/>R</TD></TR></TABLE>>]', (new DotWriter())->write($rig, true));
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
