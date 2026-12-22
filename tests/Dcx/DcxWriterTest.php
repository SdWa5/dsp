<?php

namespace App\Tests\Dcx;

use App\Dcx\Dcx;
use App\Dcx\DcxFile;
use App\Dcx\DcxWriter;
use App\Dcx\Frame;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DcxWriterTest extends TestCase
{
    private string $directory;
    private DcxWriter $writer;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/dcx-writer-'.bin2hex(random_bytes(4));
        $this->writer = new DcxWriter($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testPlansValuesWithoutWriting(): void
    {
        $port = new FakePort(FieldState::state());

        $plan = $this->writer->values(new Dcx($port), ['out1.gain=-3']);

        self::assertSame(['out1.gain'], array_column($plan->rows(), 'path'));
        self::assertEqualsWithDelta(-3.0, (float) $plan->rows()[0]['write'], 0.01);
        self::assertSame([], $port->sent(Frame::DIRECT));
    }

    public function testAValueTheDeviceHoldsAlreadyIsNoChange(): void
    {
        $dcx = new Dcx(new FakePort(FieldState::state()->with(5, 3, 1)));

        self::assertSame([], $this->writer->values($dcx, ['out1.mute=on'])->changes);
    }

    public function testAPathNamedTwiceIsRefused(): void
    {
        $this->expectExceptionMessage('out1.gain is named twice.');
        $this->writer->values(new Dcx(new FakePort(FieldState::state())), ['out1.gain=-3', 'out1.gain=-4']);
    }

    public function testNoValueAtAllIsRefused(): void
    {
        $this->expectExceptionMessage('Name at least one path=value.');
        $this->writer->values(new Dcx(new FakePort(FieldState::state())), []);
    }

    public function testALinkedWayGetsTheSameValue(): void
    {
        $dcx = new Dcx(new FakePort(DcxFile::load(__DIR__.'/../../files/presets/2026-12-17-links.dcx.json')));

        $plan = $this->writer->values($dcx, ['out1.lowpass_frequency=1000']);

        self::assertSame(['out1.lowpass_frequency', 'out3.lowpass_frequency', 'out5.lowpass_frequency'], array_column($plan->rows(), 'path'));
        self::assertSame(['setup.stereolink', 'setup.crossover_link'], $plan->links());
    }

    public function testASecondBackupInTheSameSecondKeepsTheFirst(): void
    {
        $dcx = new Dcx(new FakePort(FieldState::state()));
        $plan = $this->writer->values($dcx, ['out1.gain=-3']);

        $files = [$this->writer->backup($dcx, $plan), $this->writer->backup($dcx, $plan), $this->writer->backup($dcx, $plan)];

        self::assertCount(3, array_unique($files));
        self::assertSame(array_reverse(array_map(basename(...), $files)), $this->writer->backups());
        self::assertSame(FieldState::state()->hash(), DcxFile::load($this->writer->backupPath(basename($files[0])))->hash());
    }

    public function testOnlyAListedBackupHasAPath(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->writer->backupPath('../before-1.json');
    }
}
