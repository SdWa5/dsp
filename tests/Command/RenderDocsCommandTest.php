<?php

namespace App\Tests\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * sdwa5-dsp:render-docs on copies of docs/measurements.md and docs/routing.md, the tab bar shared with the hand
 * drawn docs/home-rig.html, and the generated pages committed in docs/ against a fresh rendering.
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

        $routing = $html['routing'];
        self::assertSame(0, substr_count($routing, '<code class="language-mermaid">'));
        self::assertStringNotContainsString('mermaid.min.js', $routing);
        self::assertStringContainsString('src="routing/krampustek-full.svg"', $routing);
        self::assertStringContainsString('href="measurements.html#setup"', $routing);
        self::assertStringContainsString('<title>Routing</title>', $routing);
        self::assertMatchesRegularExpression(
            '~<section class="band top"><div class="wrap md">\s*<h1 id="routing">Routing</h1>\s*<p>.*?</p>\s*</div></section>\s*<main class="band">~s',
            $routing,
        );
        self::assertSame(1, substr_count($routing, '<h1'));
    }

    public function testMissingSourceFails(): void
    {
        $tester = $this->tester('sdwa5-dsp:render-docs');

        self::assertSame(Command::FAILURE, $tester->execute(['pages' => [$this->dir.'/nothing.md']]));
        self::assertStringContainsString('No such page', $tester->getDisplay());
    }

    public function testHomeRigCarriesTheSharedTabs(): void
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(\Twig\Environment::class, $twig);
        $tabs = $twig->render('report/_tabs.html.twig', ['current' => 'home-rig.html']);

        self::assertStringContainsString($tabs, (string) file_get_contents(self::docs('home-rig.html')));
    }

    /**
     * A commit that edits a source or a template without regenerating the pages fails here.
     */
    public function testCommittedPagesAreCurrent(): void
    {
        $html = $this->render();
        $sessions = $this->dir.'/home-sessions.html';
        $status = $this->tester('sdwa5-dsp:session-report')->execute(['dirs' => ['tests/fixtures/home-bose', 'tests/fixtures/home-bose-b'], '--out' => $sessions]);
        self::assertSame(Command::SUCCESS, $status);
        $html['home-sessions'] = (string) file_get_contents($sessions);

        foreach ($html as $name => $fresh) {
            $hint = "docs/$name.html is stale; run bin/console sdwa5-dsp:render-docs and sdwa5-dsp:session-report tests/fixtures/home-bose tests/fixtures/home-bose-b";
            self::assertSame((string) file_get_contents(self::docs("$name.html")), $fresh, $hint);
        }
    }

    /**
     * @return array{measurements: string, routing: string}
     */
    private function render(): array
    {
        $pages = [];
        foreach (['measurements', 'routing'] as $name) {
            copy(self::docs("$name.md"), "$this->dir/$name.md");
            $pages[] = "$this->dir/$name.md";
        }

        self::assertSame(Command::SUCCESS, $this->tester('sdwa5-dsp:render-docs')->execute(['pages' => $pages]));

        return [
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
                    '/^`?(home-rig|home-sessions|routing|measurements)\.(html|md)`?$/',
                    $text,
                    basename($file).': a link to a tab page carries the tab title, such as [Rig geometry](home-rig.html)',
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
