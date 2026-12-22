<?php

namespace App\Tests\Command;

use App\Routing\Collapse;
use App\Routing\DotWriter;
use App\Routing\RigLoader;
use App\Routing\SvgPostProcessor;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\ExecutableFinder;

/**
 * sdwa5-dsp:render-routing and the diagrams committed in docs/routing/. The freshness checks compare DOT and the
 * hash stamped into each SVG, so they need no Graphviz and run on GitHub too.
 */
final class RenderRoutingCommandTest extends KernelTestCase
{
    private const DIR = __DIR__.'/../../docs/routing';

    public function testCommittedDiagramsAreCurrent(): void
    {
        $hint = 'run bin/console sdwa5-dsp:render-routing';
        $expected = [];
        foreach (glob(self::DIR.'/*.yaml') ?: [] as $model) {
            $base = basename($model, '.yaml');
            $loaded = (new RigLoader())->load($model);
            foreach (Collapse::views($loaded) as $view => $rig) {
                $dot = (new DotWriter())->write($rig, $loaded->padsLabels($view));
                $expected[] = "$base-$view.dot";
                self::assertFileExists(self::DIR."/$base-$view.dot", $hint);
                self::assertSame($dot, file_get_contents(self::DIR."/$base-$view.dot"), "$base-$view.dot is stale; $hint");
                self::assertStringContainsString(SvgPostProcessor::stamp($dot), (string) file_get_contents(self::DIR."/$base-$view.svg"), "$base-$view.svg is stale; $hint");
            }
        }

        $committed = array_map('basename', glob(self::DIR.'/*.dot') ?: []);
        sort($expected);
        self::assertSame($expected, $committed, "docs/routing holds diagrams of views that no longer exist; $hint");
    }

    public function testRoutingPageShowsEveryView(): void
    {
        $page = (string) file_get_contents(self::DIR.'/../routing.md');
        preg_match_all('~\(routing/([a-z0-9-]+\.svg)\)~', $page, $references);

        $svgs = array_map('basename', glob(self::DIR.'/*.svg') ?: []);
        $shown = $references[1];
        sort($shown);
        self::assertSame($svgs, $shown, 'every SVG of docs/routing appears exactly once in docs/routing.md');
    }

    public function testWritesSvg(): void
    {
        if (null === (new ExecutableFinder())->find('dot')) {
            self::markTestSkipped('Graphviz dot is missing');
        }

        $dir = sys_get_temp_dir().'/sdwa5-dsp-routing-'.bin2hex(random_bytes(4));
        mkdir($dir);
        copy(self::DIR.'/bench.yaml', "$dir/bench.yaml");
        touch("$dir/bench-gone.svg");

        try {
            $tester = new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:render-routing'));
            self::assertSame(Command::SUCCESS, $tester->execute(['rigs' => ["$dir/bench.yaml"]]));

            $svg = (string) file_get_contents("$dir/bench-overview.svg");
            self::assertStringContainsString(SvgPostProcessor::stamp((string) file_get_contents("$dir/bench-overview.dot")), $svg);
            self::assertStringContainsString('prefers-color-scheme: dark', $svg);
            self::assertStringContainsString('t.racks 8x8 Matrix', $svg);
            self::assertFileDoesNotExist("$dir/bench-gone.svg");
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    public function testUnknownRigFails(): void
    {
        if (null === (new ExecutableFinder())->find('dot')) {
            self::markTestSkipped('Graphviz dot is missing');
        }

        $tester = new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:render-routing'));

        self::assertSame(Command::FAILURE, $tester->execute(['rigs' => ['nothing']]));
        self::assertStringContainsString('No such rig: nothing', $tester->getDisplay());
    }
}
