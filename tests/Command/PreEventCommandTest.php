<?php

namespace App\Tests\Command;

use App\AppVersion;
use App\Bridge\BridgeClient;
use App\Command\PreEventCommand;
use App\Dcx\Dcx;
use App\Dcx\DcxFile;
use App\Dcx\DcxPort;
use App\Event\PreEventCheck;
use App\Preset\MatrixPreset;
use App\Preset\PresetLibrary;
use App\Tests\Dcx\FakePort;
use App\Tests\Dcx\FieldState;
use App\Tests\Support\BridgeProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class PreEventCommandTest extends TestCase
{
    private BridgeProcess $process;
    private string $directory;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->process = new BridgeProcess();
        $this->directory = sys_get_temp_dir().'/pre-event-command-'.bin2hex(random_bytes(4));
        $preset = new MatrixPreset($this->directory.'/backups');
        $port = new FakePort(FieldState::state());
        $files = new Filesystem();
        $files->dumpFile($this->directory.'/composer.json', '{"version": "1.2.3"}');
        $files->dumpFile($this->directory.'/presets/show.bin', $preset->read(new BridgeClient($this->process->socket)));
        DcxFile::save(FieldState::state(), new Dcx($port), $this->directory.'/presets/show.dcx.json');
        $check = new PreEventCheck(new AppVersion($this->directory.'/composer.json'), $preset, new PresetLibrary($this->directory.'/presets'), static fn (): array => ['active', 'active', 'active']);
        $this->tester = new CommandTester(new PreEventCommand($check, new DcxPort(static fn (string $device): FakePort => $port), $this->process->socket));
    }

    protected function tearDown(): void
    {
        $this->process->stop();
        (new Filesystem())->remove($this->directory);
    }

    public function testPrintsEightLinesAndFailsOnOne(): void
    {
        self::assertSame(Command::SUCCESS, $this->tester->execute(['matrix' => 'show', 'dcx' => 'show', '--expect-version' => '1.2.3']));
        self::assertCount(8, explode("\n", trim($this->tester->getDisplay())));
        self::assertStringContainsString('✓ matrix   The 8x8 holds show.', $this->tester->getDisplay());

        self::assertSame(Command::FAILURE, $this->tester->execute(['matrix' => 'show', 'dcx' => 'show', '--expect-version' => '1.2.4']));
        self::assertStringContainsString('✗ version  Version 1.2.3 runs, not 1.2.4.', $this->tester->getDisplay());

        self::assertSame(Command::FAILURE, $this->tester->execute(['matrix' => 'missing', 'dcx' => 'show']));
    }
}
