<?php

namespace App\Tests\Measurement;

use App\Measurement\WavTail;
use App\Measurement\WavWriter;
use PHPUnit\Framework\TestCase;

/**
 * Reading the newest frames of a growing file and a frame range of a finished one.
 */
final class WavTailTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/sdwa5-dsp-wavtail-'.getmypid().'.wav';
        WavWriter::write($this->path, [[0.1, 0.2, 0.3, 0.4], [0.25, 0.25, 0.25, 0.25]]);
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testNewestReturnsTheEndFrame(): void
    {
        self::assertSame(4, WavTail::newest($this->path, 2, [1])['end'] ?? null);
    }

    public function testRangeSumsAllChannels(): void
    {
        $range = WavTail::range($this->path, 1, 2);

        self::assertNotNull($range);
        self::assertSame(48000, $range['rate']);
        self::assertEqualsWithDelta([0.45, 0.55], $range['samples'], 1e-5);
    }

    public function testRangeReadsTheGivenChannels(): void
    {
        self::assertEqualsWithDelta([0.25, 0.25], WavTail::range($this->path, 1, 2, [2])['samples'] ?? null, 1e-5);
    }

    public function testRangeOfAMissingChannelThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        WavTail::range($this->path, 0, 2, [3]);
    }

    public function testRangeOutsideTheDataIsNull(): void
    {
        self::assertNull(WavTail::range($this->path, 3, 2));
        self::assertNull(WavTail::range($this->path, -1, 2));
        self::assertNull(WavTail::range($this->path.'.missing', 0, 2));
    }
}
