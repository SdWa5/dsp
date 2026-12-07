<?php

namespace App\Tests\Command;

use App\Bridge\BridgeClient;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeDuplex;
use App\Tests\Support\TuningBase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * sdwa5-dsp:tune against a bridge subprocess on the simulated device, with FakeDuplex as the room.
 */
final class TuneCommandTest extends KernelTestCase
{
    private BridgeProcess $bridge;
    private BridgeClient $client;
    private string $directory;

    protected function setUp(): void
    {
        FakeDuplex::reset();
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-tune-'.bin2hex(random_bytes(4));
        $this->bridge = new BridgeProcess();
        $this->client = new BridgeClient($this->bridge->socket);
        TuningBase::apply($this->client);
    }

    protected function tearDown(): void
    {
        $this->bridge->stop();
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $input
     */
    private function tune(array $input): CommandTester
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:tune'));
        $tester->execute($input + ['--socket' => $this->bridge->socket, '--dir' => $this->directory], ['interactive' => false]);

        return $tester;
    }

    public function testTakePrintsTheShotsAndSavesTheJson(): void
    {
        $tester = $this->tune(['action' => 'take', 'args' => ['out1', 'out2'], '--save' => 'pair']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        self::assertStringContainsString('Out1', $display);
        self::assertMatchesRegularExpression('/Out2\s+\+0\.26\d ms, \+12\.\d\d samples/', $display);
        self::assertStringContainsString('1kHz', $display);
        self::assertFileExists($this->directory.'/pair.json');
    }

    public function testSetWritesThroughTheHistoryOp(): void
    {
        $tester = $this->tune(['action' => 'set', 'args' => ['outputs.1.phase=true', 'outputs.1.delay=5', 'outputs.1.delay=12']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $state = $this->client->request('state');
        self::assertIsArray($state);
        self::assertTrue($state['outputs'][1]['phase']);
        self::assertSame(12, $state['outputs'][1]['delay']);
        self::assertStringContainsString('outputs.1.delay', $tester->getDisplay());
    }

    public function testSetRefusesAnUnknownPath(): void
    {
        $tester = $this->tune(['action' => 'set', 'args' => ['outputs.1.nothing=1']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Unknown setting', $tester->getDisplay());
    }
}
