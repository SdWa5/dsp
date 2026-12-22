<?php

namespace App\Tests\Dcx;

use App\Dcx\Dcx;
use App\Dcx\DcxFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DcxFileTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir().'/dcx-file-'.bin2hex(random_bytes(4)).'/state.json';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(\dirname($this->file));
    }

    public function testASavedStateLoadsAgain(): void
    {
        $state = FieldState::state();
        DcxFile::save($state, new Dcx(new FakePort($state)), $this->file);

        self::assertSame($state->hash(), DcxFile::load($this->file)->hash());
        self::assertSame(DcxFile::FORMAT, json_decode((string) file_get_contents($this->file), true)['format']);
    }

    public function testADamagedFileIsRefused(): void
    {
        $state = FieldState::state();
        DcxFile::save($state, new Dcx(new FakePort($state)), $this->file);
        $saved = (array) json_decode((string) file_get_contents($this->file), true);
        (new Filesystem())->dumpFile($this->file, (string) json_encode(['sha256' => str_repeat('0', 64)] + $saved));

        $this->expectExceptionMessage('is damaged');
        DcxFile::load($this->file);
    }

    public function testAFileOfAnotherPortNeedsAWord(): void
    {
        $state = FieldState::state();
        DcxFile::save($state, new Dcx(new FakePort($state)), $this->file);
        $saved = (array) json_decode((string) file_get_contents($this->file), true);
        (new Filesystem())->dumpFile($this->file, (string) json_encode(['port' => '/dev/ttyUSB7'] + $saved));
        $dcx = new Dcx(new FakePort($state));

        DcxFile::checkTarget($this->file, $dcx, true);
        $this->expectExceptionMessage('was saved from DCX2496 0 on /dev/ttyUSB7');
        DcxFile::checkTarget($this->file, $dcx, false);
    }
}
