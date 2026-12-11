<?php

namespace App\Tests\Measurement;

use App\Measurement\Analyzer;
use App\Measurement\DelaySearch;
use App\Measurement\WavReader;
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
        $this->playedTake(100);
        file_put_contents($this->directory.'/settings.json', json_encode(['size' => 16384]));
        $this->state(1, 2);
        $analyzer = new Analyzer($this->directory);

        $analyzer->follow($this->directory.'/take.wav');
        $frame = $analyzer->step();
        $next = $analyzer->step(2);

        self::assertIsArray($frame);
        self::assertSame('played', $frame['reference_source']);
        self::assertSame(100, $frame['delay']);
        self::assertSame(1, $frame['polarity']);
        self::assertIsArray($next);
        self::assertSame(100, $next['delay'], 'frames between searches show the last result');
    }

    public function testTheImpulseResponseOnlyWhenAsked(): void
    {
        $this->playedTake(100);
        $this->state(1, 2);
        $analyzer = new Analyzer($this->directory);
        $analyzer->follow($this->directory.'/take.wav');

        file_put_contents($this->directory.'/settings.json', json_encode(['size' => 8192]));
        $without = $analyzer->step();
        file_put_contents($this->directory.'/settings.json', json_encode(['size' => 8192, 'impulse' => true]));
        $with = $analyzer->step(2);

        self::assertIsArray($without);
        self::assertIsArray($with);
        self::assertNull($without['ir']);
        self::assertFalse($without['settings']['impulse']);
        self::assertIsArray($with['ir']);
        self::assertTrue($with['settings']['impulse']);
        self::assertLessThan(8192, \strlen((string) json_encode($without)), 'a frame without the impulse response stays under 8 kB');
    }

    /**
     * The second mic gets its own curves from the same capture against the same reference: half the level reads
     * 6 dB lower in its transfer; an input the take lacks gives an error of its own, the shown mic none.
     */
    public function testTheSecondMicHasItsOwnCurves(): void
    {
        $this->playedTake(100);
        $mic = WavReader::parse((string) file_get_contents($this->directory.'/take.wav'), 1)['samples'];
        WavWriter::write($this->directory.'/take.wav', [$mic, array_map(static fn (float $s): float => $s / 2, $mic)]);
        $this->state(1, 3);
        $analyzer = new Analyzer($this->directory);
        $analyzer->follow($this->directory.'/take.wav');

        file_put_contents($this->directory.'/settings.json', json_encode(['size' => 8192, 'delay' => 100, 'second' => 2]));
        $frame = $analyzer->step();
        file_put_contents($this->directory.'/settings.json', json_encode(['size' => 8192, 'delay' => 100, 'second' => 4]));
        $missing = $analyzer->step(2);
        file_put_contents($this->directory.'/settings.json', json_encode(['size' => 8192, 'delay' => 100]));
        $none = $analyzer->step(3);

        self::assertIsArray($frame);
        self::assertSame(2, $frame['second']['input']);
        $band = array_search(1000.0, array_map(static fn (float $f): float => round($f, -2), $frame['freqs']), true);
        self::assertIsInt($band);
        $gain = static fn (array $f): float => 10 * log10(($f['re'][$band] ** 2 + $f['im'][$band] ** 2) / $f['ref'][$band] ** 2);
        self::assertEqualsWithDelta($gain($frame) - 6.02, $gain($frame['second']), 0.1);
        self::assertGreaterThan(0.95, min([1.0, ...self::coherence($frame['second'])]));
        self::assertIsArray($missing);
        self::assertSame(['input' => 4, 'error' => 'This take records no input 4.'], $missing['second']);
        self::assertIsArray($none);
        self::assertNull($none['second']);
    }

    public function testTheDelayLineAlignsALongDelayAtASmallFftSize(): void
    {
        $this->playedTake(7700);
        $this->state(1, 2);
        $analyzer = new Analyzer($this->directory);
        $analyzer->follow($this->directory.'/take.wav');

        file_put_contents($this->directory.'/settings.json', json_encode(['size' => 8192, 'delay' => 7700]));
        $aligned = $analyzer->step();
        file_put_contents($this->directory.'/settings.json', json_encode(['size' => 8192, 'delay' => 0]));
        $unaligned = $analyzer->step(2);

        self::assertIsArray($aligned);
        self::assertIsArray($unaligned);
        self::assertSame(7700, $aligned['delay']);
        $coherence = self::coherence($aligned);
        self::assertNotEmpty($coherence);
        self::assertGreaterThan(0.95, min([1.0, ...$coherence]), 'every band 1 to 10 kHz');
        self::assertLessThan(0.3, array_sum(self::coherence($unaligned)) / \count($coherence));
    }

    public function testAChangedTakeDropsTheLastSearch(): void
    {
        $this->playedTake(100);
        $this->state(1, 2);
        $analyzer = new Analyzer($this->directory);
        $analyzer->follow($this->directory.'/take.wav');
        $analyzer->step();

        rename($this->directory.'/take.wav', $this->directory.'/other.wav');
        rename($this->directory.'/take.play.wav', $this->directory.'/other.play.wav');
        $analyzer->follow($this->directory.'/other.wav');
        $frame = $analyzer->step(2);

        self::assertIsArray($frame);
        self::assertNull($frame['delay']);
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
     * A laptop-rig take: noise played into take.play.wav, heard $delay frames later in take.wav.
     */
    private function playedTake(int $delay): void
    {
        $frames = DelaySearch::SPAN + DelaySearch::RANGE + 8192;
        mt_srand(7);
        $noise = [];
        for ($i = 0; $i < $frames; ++$i) {
            $noise[] = mt_rand(-1000, 1000) / 4000;
        }
        WavWriter::write($this->directory.'/take.play.wav', [$noise, array_fill(0, $frames, 0.0)]);
        $mic = array_merge(array_fill(0, $delay, 0.0), \array_slice($noise, 0, $frames - $delay));
        WavWriter::write($this->directory.'/take.wav', [$mic, array_fill(0, $frames, 0.0)]);
    }

    /**
     * Coherence |Sxy|²/(Sxx·Syy) of one frame per band from 1 to 10 kHz.
     *
     * @param array<string, mixed> $frame
     *
     * @return list<float>
     */
    private static function coherence(array $frame): array
    {
        $coherence = [];
        foreach ($frame['freqs'] as $i => $hz) {
            if ($hz >= 1000 && $hz <= 10000) {
                $coherence[] = ($frame['re'][$i] ** 2 + $frame['im'][$i] ** 2) / ($frame['mic'][$i] * $frame['ref'][$i]);
            }
        }

        return $coherence;
    }

    public function testFollowOffKeepsTheShownInputs(): void
    {
        $this->state(1, 3);
        $analyzer = new Analyzer($this->directory);

        $analyzer->follow($this->take(2), 'default', [2], null);

        self::assertFalse($analyzer->status()['follow']);
        self::assertSame(1, $analyzer->status()['mic']);
        self::assertSame(3, $analyzer->status()['reference']);
    }

    public function testFollowOnStartsAnIdleAnalyzerWithTheTakesInputs(): void
    {
        $analyzer = new Analyzer($this->directory);
        $analyzer->setFollow(true);

        $analyzer->follow($this->take(3), 'hw:take', [2], 3);
        $status = $analyzer->status();

        self::assertTrue($status['follow']);
        self::assertTrue($status['following']);
        self::assertSame('hw:take', $status['device']);
        self::assertSame(2, $status['mic']);
        self::assertSame(3, $status['reference']);
        self::assertSame('take', $status['takes'][0]['name']);
        self::assertIsArray($analyzer->step());
    }

    public function testFollowOnWithoutADeviceStaysIdle(): void
    {
        $analyzer = new Analyzer($this->directory);
        $analyzer->setFollow(true);

        $analyzer->follow($this->take(2));

        self::assertFileDoesNotExist($this->directory.'/state.json');
    }

    public function testTheNewestTakeIsShownUnlessAnotherIsSelected(): void
    {
        $analyzer = new Analyzer($this->directory);
        $analyzer->setFollow(true);
        $first = $this->take(2);
        $second = $this->directory.'/second.wav';
        copy($first, $second);

        $analyzer->follow($first, 'default', [1, 2], null);
        $analyzer->follow($second, 'default', [1], 2);
        self::assertSame($second, $analyzer->status()['selected']['source']);
        self::assertSame(2, $analyzer->status()['reference']);

        $status = $analyzer->select($first, 2);
        self::assertSame(['source' => $first, 'mic' => 2], $status['selected']);
        self::assertNull($status['reference']);
        self::assertCount(2, $status['takes']);

        $this->expectException(\InvalidArgumentException::class);
        $analyzer->select($first, 3);
    }

    public function testResumesOnlyAfterTheShotGap(): void
    {
        $take = $this->take(2);
        touch($take, time() - Analyzer::SHOT_GAP - 2);
        $own = ['device' => 'default', 'mic' => 1, 'reference' => null, 'seconds' => 60];
        $this->state(1, null, ['source' => $take, 'followed' => time() - Analyzer::SHOT_GAP - 2, 'own' => $own]);
        $analyzer = new Analyzer($this->directory);
        $analyzer->setFollow(true);
        $now = microtime(true);

        self::assertNull($analyzer->resume(null, $now), 'A held lock keeps the take');
        self::assertNull($analyzer->resume($now - 1, $now), 'A gap between shots keeps the take');
        self::assertSame('resume', $analyzer->resume($now - Analyzer::SHOT_GAP - 1, $now));

        $this->state(1, null, ['source' => $take, 'followed' => time() - Analyzer::SHOT_GAP - 2]);
        self::assertSame('stop', $analyzer->resume($now - Analyzer::SHOT_GAP - 1, $now), 'Without an own capture the analyzer ends');

        touch($take);
        self::assertNull($analyzer->resume($now - Analyzer::SHOT_GAP - 1, $now), 'A growing take keeps it');
    }

    public function testAnEndedTakeWithoutAnOwnCaptureEndsTheAnalyzer(): void
    {
        $take = $this->take(2);
        touch($take, time() - Analyzer::SHOT_GAP - 2);
        $this->state(1, null, ['source' => $take, 'followed' => time() - Analyzer::SHOT_GAP - 2]);
        $analyzer = new Analyzer($this->directory);
        $analyzer->setFollow(true);
        $clock = 0;

        // The first step only notes the free lock; the sleeps stand in for the shot gap
        $analyzer->run(static function () use (&$clock): void {
            ++$clock;
            if ($clock > 1) {
                throw new \LogicException('The analyzer kept running.');
            }
            usleep((int) ((Analyzer::SHOT_GAP + 0.2) * 1e6));
        });

        self::assertFileDoesNotExist($this->directory.'/state.json');
        self::assertTrue($analyzer->following(), 'The toggle stays');
    }

    public function testSeesAMeasurementLockWithoutTakingIt(): void
    {
        $socket = $this->directory.'/bridge.sock';
        $lock = fopen($this->directory.'/bridge.measure.lock', 'c');
        self::assertNotFalse($lock);
        $analyzer = new Analyzer($this->directory, socket: $socket);

        self::assertFalse($analyzer->lockHeld());
        flock($lock, \LOCK_EX);
        self::assertTrue($analyzer->lockHeld());
        flock($lock, \LOCK_UN);
        fclose($lock);
        self::assertFalse((new Analyzer($this->directory))->lockHeld(), 'No socket, no probe');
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
