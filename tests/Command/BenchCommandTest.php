<?php

namespace App\Tests\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The option checks of sdwa5-dsp:bench; the run itself is covered by BenchTest.
 */
final class BenchCommandTest extends KernelTestCase
{
    public function testRefusesAMicMapWithoutTwoOutputs(): void
    {
        $tester = $this->bench(['--mic-map' => 'out7:5']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('exactly two outputs', $tester->getDisplay());
    }

    public function testRefusesAReferenceThatIsOneOfTheLoopbacks(): void
    {
        $tester = $this->bench(['--reference-output' => 'out5']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('third output', $tester->getDisplay());
    }

    /**
     * @param array<string, string> $input
     */
    private function bench(array $input): CommandTester
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:bench'));
        $tester->execute($input + ['--yes' => true, '--socket' => '/nonexistent.sock'], ['interactive' => false]);

        return $tester;
    }
}
