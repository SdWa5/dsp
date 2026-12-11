<?php

namespace App\Tests\Tuning\Report;

use App\Tuning\Report\SessionTakes;
use PHPUnit\Framework\TestCase;

final class SessionTakesTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../fixtures';

    public function testNamesTakesByPatternInNameOrder(): void
    {
        $takes = new SessionTakes([self::FIXTURES.'/home-bose']);

        self::assertSame(['a2-full-1', 'a2-full-2', 'a2-full-3', 'a2-full-4', 'a2-full-5'], $takes->named('/^a2-full-\d+$/'));
        self::assertTrue($takes->has(['a2-full-1', 'a3-cut']));
        self::assertFalse($takes->has(['a2-full-1', 'xo-1']));
        self::assertNull($takes->speakerSpec);
    }

    public function testReadsTheGeometryOffset(): void
    {
        self::assertNotNull((new SessionTakes([self::FIXTURES.'/home-bose']))->geometryOffset);
    }

    public function testDirectoryWithoutTakesThrows(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-takes-'.bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            $this->expectException(\InvalidArgumentException::class);
            new SessionTakes([$dir]);
        } finally {
            rmdir($dir);
        }
    }
}
