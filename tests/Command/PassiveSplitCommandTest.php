<?php

declare(strict_types=1);

namespace App\Tests\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class PassiveSplitCommandTest extends KernelTestCase
{
    /**
     * The figures the page of the top in SdWa5/3d and the TODO name.
     */
    public function testTheDesignIsAboutAsGoodAsTheBestBoard(): void
    {
        $tester = $this->search('tests/fixtures/hall-2026-12-16');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        $rows = array_values(array_filter(explode("\n", $tester->getDisplay()), static fn (string $line): bool => str_starts_with($line, '| originals ')));
        self::assertCount(6, $rows);
        foreach ($rows as $row) {
            [, , , , $former, $design, , $best] = array_map(trim(...), explode('|', $row));
            self::assertLessThan((float) $former - 0.4, (float) $design, $row);
            self::assertLessThan((float) $best + 0.4, (float) $design, $row);
        }
        self::assertStringContainsString('The two originals differ by 0.9', $tester->getDisplay());
    }

    public function testAFolderWithoutParameterChecksFails(): void
    {
        $tester = $this->search('tests/fixtures');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('No param-checks-*.json', $tester->getDisplay());
    }

    private function search(string $takes): CommandTester
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:passive-split'));
        $tester->execute(['takes' => $takes]);

        return $tester;
    }
}
