<?php

declare(strict_types=1);

namespace App\Tests\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SpeakerGraphsCommandTest extends KernelTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sdwa5-dsp-speakers-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * A commit that changes a table, a take, a preset or the drawing without the graphs fails here.
     */
    public function testCommittedGraphsAreCurrent(): void
    {
        self::assertSame(Command::SUCCESS, $this->draw($this->dir)->getStatusCode());

        $hint = 'docs/speakers is stale; run tools/render-docs.sh';
        self::assertSame(self::files($this->dir), self::files(\dirname(__DIR__, 2).'/docs/speakers'), $hint);
    }

    public function testAMissingFolderFails(): void
    {
        $tester = $this->draw($this->dir.'/missing');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Cannot write', $tester->getDisplay());
    }

    public function testAFolderWithoutParameterChecksFails(): void
    {
        $tester = $this->draw($this->dir, takes: 'tests/fixtures');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('No param-checks-*.json', $tester->getDisplay());
    }

    public function testAFolderWithoutFineCurvesFails(): void
    {
        $tester = $this->draw($this->dir, krampustek: 'tests/fixtures');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('No hires-*.json', $tester->getDisplay());
    }

    /**
     * @return array<string, string> content by name
     */
    private static function files(string $dir): array
    {
        $files = [];
        foreach (glob($dir.'/*') ?: [] as $file) {
            $files[basename($file)] = (string) file_get_contents($file);
        }

        return $files;
    }

    private function draw(string $out, string $takes = 'tests/fixtures/hall-2026-12-16', string $krampustek = 'tests/fixtures/krampustek-2026-12-19'): CommandTester
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:speaker-graphs'));
        $tester->execute(['base' => 'files/presets/2026-12-18-hall-tuned', 'takes' => $takes, 'krampustek' => $krampustek, '--out' => $out]);

        return $tester;
    }
}
