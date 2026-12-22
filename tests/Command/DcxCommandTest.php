<?php

namespace App\Tests\Command;

use App\Command\DcxCommand;
use App\Dcx\DcxFile;
use App\Dcx\DcxWriter;
use App\Dcx\Frame;
use App\Tests\Dcx\FakePort;
use App\Tests\Dcx\FieldState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The bench sequence against the simulated DCX2496: search, readback, one write and its restore.
 */
final class DcxCommandTest extends TestCase
{
    private string $directory;
    private FakePort $port;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/dcx-command-'.bin2hex(random_bytes(4));
        $this->port = new FakePort(FieldState::state(), 'Tecnare');
        $this->tester = new CommandTester(new DcxCommand(new DcxWriter($this->directory), fn (string $device): FakePort => $this->port));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testSearchAndPing(): void
    {
        self::assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'search']));
        self::assertStringContainsString('Tecnare', $this->tester->getDisplay());

        self::assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'ping']));
        self::assertMatchesRegularExpression('/In C\s+0 dB\s+limit/', $this->tester->getDisplay());
    }

    public function testStateShowsTheOutputsAndSaves(): void
    {
        $file = $this->directory.'/field.json';

        self::assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'state', '--save' => $file]));

        $display = $this->tester->getDisplay();
        self::assertMatchesRegularExpression('/Out2\s+A\s+\+0\.0 dB\s+muted\s+Normal\s+6\.499 ms\s+but24 2510 Hz\s+off/', $display);
        self::assertSame(FieldState::state()->hash(), DcxFile::load($file)->hash());
    }

    public function testSetAsksAndWritesNothingWithoutYes(): void
    {
        $this->tester->setInputs(['no']);

        self::assertSame(Command::FAILURE, $this->tester->execute(['action' => 'set', 'values' => ['out1.mute=off']], ['interactive' => true]));
        self::assertSame([], $this->port->sent(Frame::DIRECT));
    }

    public function testSetThenRestoreTheBackup(): void
    {
        self::assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'set', 'values' => ['out1.mute=off', 'out1.gain=-3'], '--yes' => true]));
        self::assertFalse($this->port->state->value(5, 3));
        self::assertSame(-3.0, $this->port->state->value(5, 2));
        self::assertSame(1, preg_match("#Undo: bin/console sdwa5-dsp:dcx restore '(\\S+\\.json)' --port='fake' --id=0\$#m", $this->tester->getDisplay(), $m));

        self::assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'restore', 'values' => [$m[1]], '--yes' => true]));
        self::assertSame(FieldState::state()->hash(), $this->port->state->hash());
    }

    public function testAFailedWriteStillPrintsTheUndo(): void
    {
        $this->port->ignored = ['5:2'];

        self::assertSame(Command::FAILURE, $this->tester->execute(['action' => 'set', 'values' => ['out1.gain=-3'], '--yes' => true]));
        $display = $this->tester->getDisplay();
        self::assertStringContainsString("Undo: bin/console sdwa5-dsp:dcx restore '", $display);
        self::assertStringContainsString('did not take every write', $display);
    }

    public function testRestoreRefusesAFileOfAnotherUnitUnlessAsked(): void
    {
        $file = $this->directory.'/other.json';
        self::assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'state', '--save' => $file]));
        $saved = (array) json_decode((string) file_get_contents($file), true);
        (new Filesystem())->dumpFile($file, (string) json_encode(['id' => 4] + $saved));
        $this->port->state = FieldState::neutral();

        self::assertSame(Command::FAILURE, $this->tester->execute(['action' => 'restore', 'values' => [$file], '--yes' => true]));
        self::assertStringContainsString('--any-target', $this->tester->getDisplay());
        self::assertSame([], $this->port->sent(Frame::DIRECT));

        self::assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'restore', 'values' => [$file], '--yes' => true, '--any-target' => true]));
        self::assertSame(FieldState::state()->hash(), $this->port->state->hash());
    }

    public function testRestoreReadsATuningBackup(): void
    {
        $file = $this->directory.'/backup-dsp2.json';
        (new Filesystem())->dumpFile($file, (string) json_encode(['device' => \App\Dcx\DcxBridge::bridgeState(FieldState::neutral())]));

        self::assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'restore', 'values' => [$file], '--yes' => true]));
        self::assertSame(FieldState::neutral()->hash(), $this->port->state->hash());
    }

    public function testBadInputFailsCleanly(): void
    {
        self::assertSame(Command::FAILURE, $this->tester->execute(['action' => 'set', 'values' => ['out7.gain=1'], '--yes' => true]));
        self::assertStringContainsString('Unknown path', $this->tester->getDisplay());
        self::assertSame([], $this->port->sent(Frame::DIRECT));
    }

    public function testSetWithTheLinksOnNamesTheLinkedWaysAndTheUndoPutsThemBack(): void
    {
        $this->port->state = DcxFile::load(__DIR__.'/../../files/presets/2026-12-17-links.dcx.json');
        $before = $this->port->state;

        self::assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'set', 'values' => ['out1.lowpass_frequency=1000'], '--yes' => true]));
        $display = $this->tester->getDisplay();
        self::assertStringContainsString('setup.stereolink, setup.crossover_link', $display);
        self::assertStringContainsString('out3.lowpass_frequency', $display);
        self::assertSame($before->raw(6, 67), $this->port->state->raw(6, 67), 'the crossover partner stays');

        self::assertSame(1, preg_match("#dcx restore '(\\S+\\.json)'#", $display, $m));
        self::assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'restore', 'values' => [$m[1]], '--yes' => true]));
        self::assertSame([], $this->port->state->diff($before));
    }

    public function testAValueNamedTwiceIsRefused(): void
    {
        self::assertSame(Command::FAILURE, $this->tester->execute(['action' => 'set', 'values' => ['out2.mute=off', 'out2.mute=on'], '--yes' => true]));
        self::assertStringContainsString('out2.mute is named twice', $this->tester->getDisplay());
        self::assertSame([], $this->port->sent(Frame::DIRECT));
    }

    public function testAUnitSlipIsRefused(): void
    {
        self::assertSame(Command::FAILURE, $this->tester->execute(['action' => 'set', 'values' => ['out3.highpass_frequency=2.5'], '--yes' => true]));
        self::assertSame([], $this->port->sent(Frame::DIRECT));
    }
}
