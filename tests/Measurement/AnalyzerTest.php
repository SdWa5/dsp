<?php

namespace App\Tests\Measurement;

use App\Measurement\Analyzer;
use App\Measurement\WavWriter;
use PHPUnit\Framework\TestCase;

/**
 * Following a take: the hand-over, frames of the take's file and the end of a take, without arecord or a worker.
 */
final class AnalyzerTest extends TestCase
{
    private const DEAD_PID = 999999999;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-analyzer-'.getmypid();
        @mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
    }

    public function testNeedsNoPcntlConstantsForPhpFpm(): void
    {
        self::assertStringNotContainsString('\\SIG', (string) file_get_contents(\dirname(__DIR__, 2).'/src/Measurement/Analyzer.php'));
    }

    public function testFollowWithoutAnAnalyzerDoesNothing(): void
    {
        (new Analyzer($this->directory))->follow($this->directory.'/take.wav');

        self::assertFileDoesNotExist($this->directory.'/state.json');
    }

    public function testFollowsTheTakeFile(): void
    {
        $this->state(1, 2);
        $take = $this->take(2);
        $analyzer = new Analyzer($this->directory);

        $analyzer->follow($take);
        $frame = $analyzer->step(3);
        $status = $analyzer->status();

        self::assertIsArray($frame);
        self::assertArrayNotHasKey('error', $frame);
        self::assertSame(3, $frame['seq']);
        self::assertGreaterThan(-20.0, max($frame['mic']));
        self::assertTrue($status['running']);
        self::assertTrue($status['following']);
        self::assertFalse($status['ended']);
    }

    public function testATakeWithoutTheAnalyzerInputsGivesAnError(): void
    {
        $this->state(1, 3);
        $analyzer = new Analyzer($this->directory);

        $analyzer->follow($this->take(2));
        $frame = $analyzer->step();

        self::assertIsArray($frame);
        self::assertSame('This take records no input 3.', $frame['error']);
    }

    public function testATakeIsFollowedBeforeItsFileExists(): void
    {
        $this->state(1, 2);
        $analyzer = new Analyzer($this->directory);

        $analyzer->follow($this->directory.'/not-yet.wav');

        self::assertTrue($analyzer->status()['following']);
        self::assertNull($analyzer->step());
    }

    public function testATakeEndsWhenItsFileStopsGrowing(): void
    {
        $take = $this->take(2);
        touch($take, time() - Analyzer::FOLLOW_IDLE - 5);
        $this->state(1, 2, ['source' => $take, 'followed' => time() - Analyzer::FOLLOW_IDLE - 5]);
        $analyzer = new Analyzer($this->directory);
        $slept = 0;

        $analyzer->run(static function () use (&$slept): void {
            ++$slept;
        });
        $status = $analyzer->status();

        self::assertSame(0, $slept);
        self::assertFalse($status['running']);
        self::assertFalse($status['following']);
        self::assertTrue($status['ended']);
    }

    public function testALaptopRigTakeUsesItsPlayedSignalAsReference(): void
    {
        mt_srand(7);
        $noise = [];
        for ($i = 0; $i < 20000; ++$i) {
            $noise[] = mt_rand(-1000, 1000) / 4000;
        }
        WavWriter::write($this->directory.'/take.play.wav', [$noise, array_fill(0, 20000, 0.0)]);
        $mic = array_merge(array_fill(0, 100, 0.0), \array_slice($noise, 0, 19900));
        WavWriter::write($this->directory.'/take.wav', [$mic, array_fill(0, 20000, 0.0)]);
        file_put_contents($this->directory.'/settings.json', json_encode(['size' => 16384]));
        $this->state(1, 2);
        $analyzer = new Analyzer($this->directory);

        $analyzer->follow($this->directory.'/take.wav');
        $frame = $analyzer->step();

        self::assertIsArray($frame);
        self::assertSame('played', $frame['reference_source']);
        self::assertSame(100, $frame['delay']);
    }

    public function testATakeWithoutAPlayFileUsesTheReferenceInput(): void
    {
        $this->state(1, 2);
        $analyzer = new Analyzer($this->directory);

        $analyzer->follow($this->take(2));
        $frame = $analyzer->step();

        self::assertIsArray($frame);
        self::assertSame('input', $frame['reference_source']);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function state(int $mic, ?int $reference, array $extra = []): void
    {
        file_put_contents($this->directory.'/state.json', json_encode($extra + [
            'pid' => self::DEAD_PID, 'worker' => null, 'device' => 'default', 'channels' => 2, 'mic' => $mic,
            'reference' => $reference, 'started' => time(), 'seconds' => 60,
        ]));
    }

    private function take(int $channels): string
    {
        $sine = [];
        for ($i = 0; $i < 8192; ++$i) {
            $sine[] = 0.5 * sin(2 * M_PI * 1000 * $i / 48000);
        }
        $path = $this->directory.'/take.wav';
        WavWriter::write($path, array_fill(0, $channels, $sine));

        return $path;
    }
}
