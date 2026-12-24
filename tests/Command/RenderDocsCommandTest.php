<?php

namespace App\Tests\Command;

use App\Docs\Numbering;
use App\Docs\PageHead;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * sdwa5-dsp:render-docs on copies of docs/event-runbook.md, docs/measurements.md and docs/routing.md, the tab bar shared with the hand
 * drawn docs/home-rig.html, docs/hall-rig.html and docs/wiring.html, and the generated pages committed in docs/ against a fresh
 * rendering.
 */
final class RenderDocsCommandTest extends KernelTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sdwa5-dsp-docs-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testRendersMeasurementsAndRouting(): void
    {
        $html = $this->render();

        $measurements = $html['measurements'];
        self::assertStringContainsString('id="field-measurement-2026-11-27-and-28"', $measurements);
        self::assertStringContainsString('<table', $measurements);
        self::assertStringContainsString('href="home-sessions.html"', $measurements);
        self::assertStringNotContainsString('href="measurements.md"', $measurements);
        self::assertStringContainsString('<pre><code class="language-bash">', $measurements);
        self::assertStringNotContainsString('mermaid.min.js', $measurements);
        self::assertStringContainsString('<a href="measurements.html" aria-current="page">', $measurements);

        $runbook = $html['event-runbook'];
        self::assertStringContainsString('<title>Event runbook</title>', $runbook);
        self::assertStringContainsString('<a href="event-runbook.html" aria-current="page">Runbook</a>', $runbook);
        self::assertStringContainsString('id="event-wizard"', $runbook);
        self::assertStringContainsString('href="routing.html#krampustek-2026-12-19"', $runbook);

        $routing = $html['routing'];
        self::assertSame(0, substr_count($routing, '<code class="language-mermaid">'));
        self::assertStringNotContainsString('mermaid.min.js', $routing);
        self::assertStringContainsString('src="routing/krampustek-full.svg"', $routing);
        self::assertStringContainsString('href="measurements.html#setup"', $routing);
        self::assertStringContainsString('<a href="event-runbook.html">event', $routing);
        self::assertStringContainsString('<title>Routing</title>', $routing);
        self::assertMatchesRegularExpression(
            '~<section class="band top"><div class="wrap md">\s*<h1 id="routing">Routing</h1>\s*<p>.*?</p>\s*</div></section>\s*<main class="band">~s',
            $routing,
        );
        self::assertSame(1, substr_count($routing, '<h1'));
    }

    public function testRoutingDiagramsFoldWithTheFirstViewPerRigOpen(): void
    {
        file_put_contents("$this->dir/folds.md", implode("\n\n", [
            '# Folds',
            'Lead.',
            '## A',
            '#### View one',
            '![one](routing/a-1.svg)',
            '#### View two',
            '![two](routing/a-2.svg)',
            '## B',
            '#### View three',
            '![three](routing/b-1.svg)',
            '![plain](other.svg)',
        ]));

        self::assertSame(Command::SUCCESS, $this->tester('sdwa5-dsp:render-docs')->execute(['pages' => ["$this->dir/folds.md"]]));
        $html = (string) file_get_contents("$this->dir/folds.html");

        self::assertSame(3, substr_count($html, '<details class="diagram"'));
        self::assertSame(2, preg_match_all('~<details class="diagram"[^>]* open~', $html));
        self::assertStringContainsString('<details class="diagram" open="" id="view-one"><summary>View one</summary><a href="routing/a-1.svg" target="_blank" rel="noopener"><img', $html);
        self::assertStringContainsString('<details class="diagram" id="view-two"><summary>View two</summary>', $html);
        self::assertStringNotContainsString('<h4', $html);
        self::assertStringContainsString('<p><img src="other.svg" alt="plain"></p>', $html);
        self::assertStringNotContainsString('details', $this->render()['measurements']);
    }

    public function testRoutingDiagramsOfEarlierRigsStartClosed(): void
    {
        file_put_contents("$this->dir/folds.md", implode("\n\n", [
            '# Folds',
            'Lead.',
            '## Earlier rigs',
            '### A',
            '![one](routing/a-1.svg)',
            '### B',
            '![two](routing/b-1.svg)',
            '## Now',
            '![three](routing/c-1.svg)',
        ]));

        self::assertSame(Command::SUCCESS, $this->tester('sdwa5-dsp:render-docs')->execute(['pages' => ["$this->dir/folds.md"]]));
        $html = (string) file_get_contents("$this->dir/folds.html");

        self::assertSame(3, substr_count($html, '<details class="diagram"'));
        self::assertSame(1, preg_match_all('~<details class="diagram"[^>]* open[^>]*><summary>([^<]*)~', $html, $open));
        self::assertStringContainsString('three', $open[1][0]);
    }

    public function testMissingSourceFails(): void
    {
        $tester = $this->tester('sdwa5-dsp:render-docs');

        self::assertSame(Command::FAILURE, $tester->execute(['pages' => [$this->dir.'/nothing.md']]));
        self::assertStringContainsString('No such page', $tester->getDisplay());
    }

    public function testHandDrawnPagesCarryTheSharedTabs(): void
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(\Twig\Environment::class, $twig);

        foreach (['home-rig.html', 'hall-rig.html', 'krampustek-rig.html', 'krampustek-sessions.html', 'wiring.html'] as $page) {
            $tabs = $twig->render('report/_tabs.html.twig', ['current' => $page]);
            self::assertStringContainsString($tabs, (string) file_get_contents(self::docs($page)), $page);
        }
    }

    /**
     * A commit that edits a source or a template without regenerating the pages fails here.
     */
    public function testCommittedPagesAreCurrent(): void
    {
        $html = $this->render();
        $sessions = $this->dir.'/home-sessions.html';
        $status = $this->tester('sdwa5-dsp:session-report')->execute(['dirs' => ['tests/fixtures/home-bose', 'tests/fixtures/home-bose-b', 'tests/fixtures/home-laptop-speakers', 'tests/fixtures/home-bose-c', 'tests/fixtures/home-matrix', 'tests/fixtures/home-crossover'], '--out' => $sessions]);
        self::assertSame(Command::SUCCESS, $status);
        $html['home-sessions'] = (string) file_get_contents($sessions);
        $hall = $this->dir.'/hall-sessions.html';
        self::assertSame(Command::SUCCESS, $this->tester('sdwa5-dsp:session-report')->execute(['dirs' => ['tests/fixtures/hall-2026-12-16'], '--out' => $hall, '--show-base' => 'files/presets/2026-12-18-hall-tuned']));
        $html['hall-sessions'] = (string) file_get_contents($hall);
        $html['overview'] = (string) file_get_contents($this->dir.'/overview.html');
        $stack = $this->dir.'/stack.html';
        self::assertSame(Command::SUCCESS, $this->tester('sdwa5-dsp:stack-report')->execute(['dump' => 'files/presets/2026-12-18-hall-tuned.bin', 'dcx' => 'files/presets/2026-12-18-hall-tuned.dcx.json', '--changes' => 'files/presets/2026-12-19-krampustek', '--out' => $stack]));
        $html['stack'] = (string) file_get_contents($stack);

        foreach ($html as $name => $fresh) {
            $hint = "docs/$name.html is stale; run tools/render-docs.sh";
            self::assertSame((string) file_get_contents(self::docs("$name.html")), PageHead::apply(Numbering::number($fresh), "$name.html"), $hint);
        }
    }

    /**
     * @return array{event-runbook: string, measurements: string, routing: string}
     */
    private function render(): array
    {
        $pages = [];
        foreach (['event-runbook', 'measurements', 'routing'] as $name) {
            copy(self::docs("$name.md"), "$this->dir/$name.md");
            $pages[] = "$this->dir/$name.md";
        }

        self::assertSame(Command::SUCCESS, $this->tester('sdwa5-dsp:render-docs')->execute(['pages' => $pages]));

        return [
            'event-runbook' => (string) file_get_contents("$this->dir/event-runbook.html"),
            'measurements' => (string) file_get_contents("$this->dir/measurements.html"),
            'routing' => (string) file_get_contents("$this->dir/routing.html"),
        ];
    }

    private static function docs(string $file): string
    {
        return \dirname(__DIR__, 2).'/docs/'.$file;
    }

    public function testTabLinksCarryTabTitles(): void
    {
        foreach (glob(\dirname(__DIR__, 2).'/docs/*.md') ?: [] as $file) {
            preg_match_all('/\[([^\]]+)\]\(/', (string) file_get_contents($file), $links);
            foreach ($links[1] as $text) {
                self::assertDoesNotMatchRegularExpression(
                    '/^`?(overview|event-runbook|home-rig|hall-rig|krampustek-rig|wiring|home-sessions|hall-sessions|krampustek-sessions|stack|routing|measurements)\.(html|md)`?$/',
                    $text,
                    basename($file).': a link to a tab page carries the tab title, such as [Home rig](home-rig.html)',
                );
            }
        }
    }

    private function tester(string $command): CommandTester
    {
        $application = new Application(self::bootKernel());

        return new CommandTester($application->find($command));
    }
}
