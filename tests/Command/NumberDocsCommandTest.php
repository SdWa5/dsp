<?php

declare(strict_types=1);

namespace App\Tests\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class NumberDocsCommandTest extends KernelTestCase
{
    public function testChecksThenNumbersAPage(): void
    {
        $page = (string) tempnam(sys_get_temp_dir(), 'number-docs-');
        file_put_contents($page, '<h2>A</h2>');
        $tester = new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:number-docs'));

        try {
            self::assertSame(Command::FAILURE, $tester->execute(['pages' => [$page], '--check' => true]));
            self::assertSame('stale '.basename($page)."\n", $tester->getDisplay(true));
            self::assertSame('<h2>A</h2>', file_get_contents($page), '--check writes nothing');

            self::assertSame(Command::SUCCESS, $tester->execute(['pages' => [$page]]));
            self::assertSame('numbered '.basename($page)."\n", $tester->getDisplay(true));
            self::assertSame('<h2><span class="num">1</span> A</h2>', file_get_contents($page));

            self::assertSame(Command::SUCCESS, $tester->execute(['pages' => [$page], '--check' => true]));
            self::assertSame('', $tester->getDisplay(true));
        } finally {
            unlink($page);
        }
    }

    public function testWritesTheTitleOfAKnownPage(): void
    {
        $dir = sys_get_temp_dir().'/number-docs-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/wiring.html", '<title>Wiring</title><h2>A</h2>');
        $tester = new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:number-docs'));

        try {
            self::assertSame(Command::SUCCESS, $tester->execute(['pages' => ["$dir/wiring.html"]]));
            $html = (string) file_get_contents("$dir/wiring.html");
            self::assertStringStartsWith('<title>Wiring of the SdWa5 sound system</title>', $html);
            self::assertStringEndsWith('<h2><span class="num">1</span> A</h2>', $html);
        } finally {
            unlink("$dir/wiring.html");
            rmdir($dir);
        }
    }

    public function testMissingPageFails(): void
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:number-docs'));

        self::assertSame(Command::FAILURE, $tester->execute(['pages' => ['docs/nothing.html']]));
        self::assertStringContainsString('No such page', $tester->getDisplay());
    }
}
