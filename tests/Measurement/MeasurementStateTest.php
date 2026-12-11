<?php

namespace App\Tests\Measurement;

use App\Measurement\MeasurementState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MeasurementStateTest extends TestCase
{
    private string $proc;

    protected function setUp(): void
    {
        $this->proc = sys_get_temp_dir().'/sdwa5-proc-'.getmypid();
        (new Filesystem())->remove($this->proc);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->proc);
    }

    public function testIdleWithoutArecord(): void
    {
        $this->process(10, 'bash');
        self::assertSame(['measuring' => false, 'captures' => []], (new MeasurementState($this->proc))->status());
    }

    public function testMeasuringWhileArecordRuns(): void
    {
        $this->process(10, 'aplay');
        $this->process(42, 'arecord');
        $this->process(7, 'arecord');
        self::assertSame(
            ['measuring' => true, 'captures' => [['pid' => 7, 'command' => 'arecord'], ['pid' => 42, 'command' => 'arecord']]],
            (new MeasurementState($this->proc))->status(),
        );
    }

    private function process(int $pid, string $command): void
    {
        (new Filesystem())->dumpFile("{$this->proc}/{$pid}/comm", $command."\n");
    }
}
