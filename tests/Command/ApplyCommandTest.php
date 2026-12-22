<?php

namespace App\Tests\Command;

use App\Bridge\BridgeClient;
use App\Command\ApplyCommand;
use App\Preset\MatrixPreset;
use App\Tests\Support\BridgeProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class ApplyCommandTest extends TestCase
{
    private const HALL = __DIR__.'/../../files/presets/2026-12-18-hall-tuned.bin';

    private BridgeProcess $process;
    private string $directory;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->process = new BridgeProcess();
        $this->directory = sys_get_temp_dir().'/apply-command-'.bin2hex(random_bytes(4));
        $this->tester = new CommandTester(new ApplyCommand(new MatrixPreset($this->directory), $this->process->socket));
    }

    protected function tearDown(): void
    {
        $this->process->stop();
        (new Filesystem())->remove($this->directory);
    }

    public function testAsksWritesAndPrintsTheUndo(): void
    {
        $preset = new MatrixPreset($this->directory);
        $bridge = new BridgeClient($this->process->socket);
        $before = $preset->read($bridge);

        $this->tester->setInputs(['no']);
        self::assertSame(Command::FAILURE, $this->tester->execute(['file' => self::HALL]));
        self::assertStringContainsString('Nothing written.', $this->tester->getDisplay());
        self::assertSame($before, $preset->read($bridge));

        $this->tester->setInputs(['yes']);
        self::assertSame(Command::SUCCESS, $this->tester->execute(['file' => self::HALL]));
        $backup = $this->directory.'/'.$preset->backups()[0];
        self::assertStringContainsString("Undo: bin/console sdwa5-dsp:apply '".$backup."'", $this->tester->getDisplay());

        self::assertSame(Command::SUCCESS, $this->tester->execute(['file' => self::HALL, '--yes' => true]));
        self::assertStringContainsString('already holds that state', $this->tester->getDisplay());
        self::assertCount(1, $preset->backups());

        self::assertSame(Command::SUCCESS, $this->tester->execute(['file' => $backup, '--yes' => true]));
        self::assertSame([], $preset->compare($bridge, $before));
    }

    public function testAMissingOrWrongFileFails(): void
    {
        self::assertSame(Command::FAILURE, $this->tester->execute(['file' => $this->directory.'/missing.bin', '--yes' => true]));
        self::assertSame(Command::FAILURE, $this->tester->execute(['file' => __FILE__, '--yes' => true]));
        self::assertDirectoryDoesNotExist($this->directory);
    }
}
