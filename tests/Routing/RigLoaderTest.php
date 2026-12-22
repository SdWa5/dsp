<?php

namespace App\Tests\Routing;

use App\Routing\Frame;
use App\Routing\Link;
use App\Routing\RigLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * RigLoader on the committed Krampustek model and on broken models, each naming the key it breaks.
 */
final class RigLoaderTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir().'/sdwa5-dsp-rig-'.bin2hex(random_bytes(4)).'.yaml';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testLoadsKrampustek(): void
    {
        $rig = (new RigLoader())->load(\dirname(__DIR__, 2).'/docs/routing/krampustek.yaml');

        self::assertCount(11, $rig->columns);
        self::assertSame('sdwa5', $rig->frames['tec']->parent);
        self::assertSame('tec', $rig->nodes['tecx']->frame);
        self::assertSame('sdwa5', $rig->frames['vim3']->parent);
        self::assertSame(Frame::SYSTEM, $rig->frames['psl']->style);
        self::assertSame(1, $rig->depth('vim3'));
        self::assertSame('psl', $rig->frames['soundcraft']->parent);
        self::assertSame("sdwa5-dsp\nbridge", $rig->nodes['bridge']->label);
        self::assertContainsEquals(new Link('pslpc', 'soundcraft', 'wifi', Link::CONTROL), $rig->links);
        self::assertContainsEquals(new Link('djmix', 'ep4000', 'booth out'), $rig->links);
        self::assertStringContainsString('ECM999', $rig->nodes['mic3']->label);
        self::assertStringContainsString('muted', $rig->nodes['tec3']->label);
        $centre = array_values(array_filter($rig->links, static fn (Link $link): bool => 'dcx' === $link->from && 'm60d' === $link->to));
        self::assertCount(1, $centre);
        self::assertStringContainsString('OUT5, OUT6 to channels 1, 2, muted', $centre[0]->label);
    }

    public function testUnpaddedNamesTheCollapsedViewsWithoutLabelPadding(): void
    {
        file_put_contents($this->file, "title: T\ncolumns: [A]\nunpadded: [overview]\nframes:\n  f: {label: F, column: A}\n  g: {label: G, column: A, parent: f}\nnodes:\n  n: {label: N, column: A, frame: g}\n");
        $rig = (new RigLoader())->load($this->file);

        self::assertFalse($rig->padsLabels('full'));
        self::assertFalse($rig->padsLabels('overview'));
        self::assertTrue($rig->padsLabels('level-1'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenModels(): iterable
    {
        $head = "title: T\ncolumns: [A, B]\n";

        yield 'unknown column' => [$head."nodes:\n  n: {label: N, column: Z}\n", 'nodes.n.column: unknown column "Z"'];
        yield 'parent declared later' => [$head."frames:\n  inner: {label: I, column: A, parent: outer}\n  outer: {label: O, column: A}\nnodes:\n  n: {label: N, column: A, frame: inner}\n", 'frames.inner.parent: frame "outer" is not declared before it'];
        yield 'unknown frame' => [$head."nodes:\n  n: {label: N, column: A, frame: f}\n", 'nodes.n.frame: unknown frame "f"'];
        yield 'link to nothing' => [$head."nodes:\n  n: {label: N, column: A}\nlinks:\n  - {from: n, to: m}\n", 'links.0.to: "m" is neither a node nor a frame'];
        yield 'id twice' => [$head."frames:\n  n: {label: F, column: A}\nnodes:\n  n: {label: N, column: A, frame: n}\n", 'nodes.n: id is also a frame'];
        yield 'bad kind' => [$head."nodes:\n  n: {label: N, column: A}\nlinks:\n  - {from: n, to: n, kind: midi}\n", 'links.0.kind: expected audio or control, got "midi"'];
        yield 'bad style' => [$head."frames:\n  f: {label: F, column: A, style: rack}\nnodes:\n  n: {label: N, column: A, frame: f}\n", 'frames.f.style: expected device or system, got "rack"'];
        yield 'empty frame' => [$head."frames:\n  f: {label: F, column: A}\nnodes:\n  n: {label: N, column: A}\n", 'frames.f: holds no node'];
        yield 'unpadded no list' => [$head."unpadded: overview\nnodes:\n  n: {label: N, column: A}\n", 'unpadded: expected a list of views'];
        yield 'unpadded unknown view' => [$head."unpadded: [level-1]\nframes:\n  f: {label: F, column: A}\nnodes:\n  n: {label: N, column: A, frame: f}\n", 'unpadded: "level-1" is no collapsed view of this rig'];
        yield 'no title' => ["columns: [A]\n", 'title: missing'];
    }

    #[DataProvider('brokenModels')]
    public function testRefusesABrokenModel(string $yaml, string $message): void
    {
        file_put_contents($this->file, $yaml);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(basename($this->file).': '.$message);
        (new RigLoader())->load($this->file);
    }
}
