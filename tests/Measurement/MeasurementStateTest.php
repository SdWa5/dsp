<?php

namespace App\Tests\Measurement;

use App\Measurement\Analyzer;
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
        self::assertSame(['measuring' => false, 'listening' => false, 'captures' => []], (new MeasurementState($this->proc))->status());
    }

    public function testMeasuringWhileArecordRuns(): void
    {
        $this->process(10, 'aplay');
        $this->process(42, 'arecord');
        $this->process(7, 'arecord');
        self::assertSame(
            [
                'measuring' => true,
                'listening' => false,
                'captures' => [['pid' => 7, 'command' => 'arecord', 'analyzer' => false], ['pid' => 42, 'command' => 'arecord', 'analyzer' => false]],
            ],
            (new MeasurementState($this->proc))->status(),
        );
    }

    public function testTheAnalyzersLiveCaptureListensWithoutMeasuring(): void
    {
        $this->process(42, 'arecord');
        self::assertSame(
            ['measuring' => false, 'listening' => true, 'captures' => [['pid' => 42, 'command' => 'arecord', 'analyzer' => true]]],
            (new MeasurementState($this->proc, $this->analyzer(42, false)))->status(),
        );
    }

    public function testATakeBesideTheLiveCaptureMeasuresAndListens(): void
    {
        $this->process(42, 'arecord');
        $this->process(50, 'arecord');
        $status = (new MeasurementState($this->proc, $this->analyzer(42, false)))->status();
        self::assertTrue($status['measuring']);
        self::assertTrue($status['listening']);
        self::assertSame([true, false], array_column($status['captures'], 'analyzer'));
    }

    public function testAPlayingTestSignalMeasuresWithoutARecording(): void
    {
        self::assertSame(
            ['measuring' => true, 'listening' => false, 'captures' => []],
            (new MeasurementState($this->proc, $this->analyzer(null, true)))->status(),
        );
    }

    public function testFollowModeAloneHoldsNothing(): void
    {
        self::assertSame(
            ['measuring' => false, 'listening' => false, 'captures' => []],
            (new MeasurementState($this->proc, $this->analyzer(null, false)))->status(),
        );
    }

    private function analyzer(?int $live, bool $lock): Analyzer
    {
        return new class($live, $lock) extends Analyzer {
            public function __construct(private readonly ?int $live, private readonly bool $lock)
            {
                parent::__construct(sys_get_temp_dir());
            }

            public function livePid(): ?int
            {
                return $this->live;
            }

            public function lockHeld(): bool
            {
                return $this->lock;
            }
        };
    }

    private function process(int $pid, string $command): void
    {
        (new Filesystem())->dumpFile("{$this->proc}/{$pid}/comm", $command."\n");
    }
}
