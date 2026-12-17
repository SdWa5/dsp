<?php

namespace App\Tests\Measurement;

use App\Measurement\TakeFile;
use PHPUnit\Framework\TestCase;

final class TakeFileTest extends TestCase
{
    public function testEveryFileSetAsideGetsAFreeName(): void
    {
        $path = sys_get_temp_dir().'/sdwa5-dsp-take-'.bin2hex(random_bytes(4)).'.play.wav';
        $base = substr($path, 0, -4);

        self::assertNull(TakeFile::setAside($path, 'failed'));
        foreach (['first', 'second'] as $i => $content) {
            file_put_contents($path, $content);
            self::assertSame($kept = \sprintf('%s.failed-%d.wav', $base, $i + 1), TakeFile::setAside($path, 'failed'));
            self::assertFileDoesNotExist($path);
            self::assertSame($content, file_get_contents($kept));
        }
        array_map(unlink(...), glob($base.'*') ?: []);
    }
}
