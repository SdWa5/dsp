<?php

namespace App\Tests\Command;

use App\Bridge\BridgeClient;
use App\Measurement\Playback;
use App\Tests\Support\BridgeProcess;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * sdwa5-dsp:countdown with the settings in var/countdown-test, against a bridge on the simulated device.
 */
final class CountdownCommandTest extends KernelTestCase
{
    private BridgeProcess $bridge;

    protected function setUp(): void
    {
        $this->bridge = new BridgeProcess();
        (new Filesystem())->remove(self::directory());
    }

    protected function tearDown(): void
    {
        $this->bridge->stop();
        (new Filesystem())->remove(self::directory());
        parent::tearDown();
    }

    private static function directory(): string
    {
        return \dirname(__DIR__, 2).'/var/countdown-test';
    }

    /**
     * @param array<string, mixed> $input
     */
    private function countdown(array $input): CommandTester
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:countdown'));
        $tester->execute($input + ['--socket' => $this->bridge->socket], ['interactive' => false]);

        return $tester;
    }

    public function testSetStoresSettingsThatShowAndTheOptionsOverride(): void
    {
        $tester = $this->countdown(['action' => 'set', 'values' => ['lead=30', 'gaps=10,5,1', 'end=on']]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Saved lead, gaps, end', $tester->getDisplay());

        $display = $this->countdown(['action' => 'show', '--chime' => 'board'])->getDisplay();

        self::assertMatchesRegularExpression('/lead\s+30/', $display);
        self::assertMatchesRegularExpression('/gaps\s+10,5,1/', $display);
        self::assertMatchesRegularExpression('/via\s+"board"/', $display);
        self::assertMatchesRegularExpression('/end\s+true/', $display);
        $stored = json_decode((string) file_get_contents(self::directory().'/settings.json'), true);
        self::assertIsArray($stored);
        self::assertSame('pa', $stored['via'], 'an option changes nothing stored');
    }

    public function testABadSettingIsRefusedAndNothingStored(): void
    {
        $tester = $this->countdown(['action' => 'set', 'values' => ['lead=-5']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The lead takes 0 to 600 seconds', $tester->getDisplay());
        self::assertFileDoesNotExist(self::directory().'/settings.json');
    }

    public function testStartCountsDownOnThePaAndLeavesThe8x8AsItWas(): void
    {
        $client = new BridgeClient($this->bridge->socket);
        $before = $client->request('state');

        self::assertStringContainsString('The lead is 0, so no countdown played.', $this->countdown(['action' => 'start'])->getDisplay());
        $tester = $this->countdown(['action' => 'start', '--lead' => '1', '--chime-outputs' => 'out3', '--chime-trim' => '-40']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Countdown of 1 s on the PA, Sine Wave 1kHz on Out3 at -40 dB.', $tester->getDisplay());
        self::assertSame($before, $client->request('state'));
        self::assertFileDoesNotExist(Playback::restoreFile($this->bridge->socket));
    }

    public function testEndSaysWhenTheEndChimesAreOff(): void
    {
        $tester = $this->countdown(['action' => 'end']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('The end chimes are off.', $tester->getDisplay());
    }
}
