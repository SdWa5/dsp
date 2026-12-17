<?php

namespace App\Tests\Dcx;

use App\Dcx\TtyPort;
use PHPUnit\Framework\TestCase;

final class TtyPortTest extends TestCase
{
    public function testALinkAndItsTargetShareOneLock(): void
    {
        $directory = sys_get_temp_dir().'/dcx-lock-'.bin2hex(random_bytes(4));
        mkdir($directory);
        touch($directory.'/ttyUSB7');
        symlink($directory.'/ttyUSB7', $directory.'/usb-FTDI_FT232R-if00-port0');
        try {
            self::assertSame('dcx-ttyUSB7.lock', TtyPort::lockName($directory.'/usb-FTDI_FT232R-if00-port0'));
            self::assertSame('dcx-ttyUSB7.lock', TtyPort::lockName($directory.'/ttyUSB7'));
            self::assertSame('dcx-ttyUSB9.lock', TtyPort::lockName('/dev/missing/ttyUSB9'));
        } finally {
            unlink($directory.'/usb-FTDI_FT232R-if00-port0');
            unlink($directory.'/ttyUSB7');
            rmdir($directory);
        }
    }
}
