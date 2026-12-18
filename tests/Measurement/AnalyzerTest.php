<?php

namespace App\Tests\Measurement;

use App\Measurement\Analyzer;
use App\Measurement\DelaySearch;
use App\Measurement\WavWriter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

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

    public function testTheWorkerRunsNicedAndUnpinnedWithoutACpuList(): void
    {
        $niced = ['nice', '-n', '10', '/usr/bin/php', 'bin/console', 'sdwa5-dsp:analyzer-worker'];

        self::assertSame($niced, Analyzer::workerCommand('/usr/bin/php', 'bin/console', null));
        self::assertSame($niced, Analyzer::workerCommand('/usr/bin/php', 'bin/console', ''));
        self::assertSame($niced, Analyzer::workerCommand('/usr/bin/php', 'bin/console', '  '));
    }

    public function testTheWorkerIsPinnedToACpuList(): void
    {
        self::assertSame(
            ['taskset', '-c', '2-4', 'nice', '-n', '10', '/usr/bin/php', 'bin/console', 'sdwa5-dsp:analyzer-worker'],
            Analyzer::workerCommand('/usr/bin/php', 'bin/console', ' 2-4 '),
        );
        self::assertSame(['taskset', '-c', '2,3,5'], \array_slice(Analyzer::workerCommand('php', 'console', '2,3,5'), 0, 3));
        self::assertSame(['taskset', '-c', '0-1,4'], \array_slice(Analyzer::workerCommand('php', 'console', '0-1,4'), 0, 3));
    }

    public function testAWrongCpuListPinsNothing(): void
    {
        foreach (['big', '2-', '-c 2', '2;reboot', '2-4,', 'a,b'] as $cpus) {
            self::assertSame('nice', Analyzer::workerCommand('php', 'console', $cpus)[0], $cpus);
        }
    }

    public function testTheContainerPassesTheCpuListOnlyWhenSet(): void
    {
        $services = (string) file_get_contents(\dirname(__DIR__, 2).'/config/services.yaml');
        // default:: keeps a board's older .env.local.php without the variable working
        self::assertStringContainsString("\$workerCpus: '%env(default::SDWA5_DSP_WORKER_CPUS)%'", $services);
    }

    public function testNoLiveCaptureWithoutAnAnalyzerOrWithADeadOne(): void
    {
        $analyzer = new Analyzer($this->directory);
        self::assertNull($analyzer->livePid());

        $this->state(1, null);
        self::assertNull($analyzer->livePid());
        $analyzer->refuseWhileLive();
    }

    public function testLiveCaptureRefusesARecordingWithoutStoppingIt(): void
    {
        // PHP under the name arecord stands in for the live capture; the process name comes from the link's name
        $program = $this->directory.'/arecord';
        symlink(\PHP_BINARY, $program);
        $process = new Process([$program, '-n', '-r', 'sleep(30);']);
        $process->start();
        $pid = (int) $process->getPid();
        for ($wait = 0; $wait < 100 && 'arecord' !== trim((string) @file_get_contents("/proc/{$pid}/comm")); ++$wait) {
            usleep(20000);
        }
        self::assertTrue($process->isRunning(), $process->getErrorOutput().$process->getOutput());
        self::assertSame('arecord', trim((string) @file_get_contents("/proc/{$pid}/comm")));
        try {
            $this->state(1, null, ['pid' => $pid]);
            $analyzer = new Analyzer($this->directory);
            self::assertSame($pid, $analyzer->livePid());
            try {
                $analyzer->refuseWhileLive();
                self::fail('A live capture refuses the recording.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('realtime analyzer', $e->getMessage());
                self::assertStringContainsString('/api/analyzer/stop', $e->getMessage());
            }
            self::assertTrue($process->isRunning());

            // Following a take, the take's arecord holds the interface, not the analyzer
            $this->state(1, null, ['pid' => $pid, 'source' => $this->directory.'/take.wav']);
            self::assertNull($analyzer->livePid());
        } finally {
            $process->stop(0);
        }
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
        self::assertSame(1, $frame['mics'][0]['input']);
        self::assertGreaterThan(-20.0, max($frame['mics'][0]['mic']));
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
        self::assertSame(100, $frame['mics'][0]['delay']);
        self::assertSame(1, $frame['mics'][0]['polarity']);
        self::assertIsArray($next);
        self::assertSame(100, $next['mics'][0]['delay'], 'frames between searches show the last result');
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
        self::assertSame(7700, $aligned['mics'][0]['delay']);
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
        self::assertNull($frame['mics'][0]['delay']);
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
     * Coherence |Sxy|²/(Sxx·Syy) of one mic of a frame per band from 1 to 10 kHz.
     *
     * @param array<string, mixed> $frame
     *
     * @return list<float>
     */
    private static function coherence(array $frame, int $index = 0): array
    {
        $coherence = [];
        $mic = $frame['mics'][$index];
        foreach ($frame['freqs'] as $i => $hz) {
            if ($hz >= 1000 && $hz <= 10000) {
                $coherence[] = ($mic['re'][$i] ** 2 + $mic['im'][$i] ** 2) / ($mic['mic'][$i] * $mic['ref'][$i]);
            }
        }

        return $coherence;
    }

    public function testEveryMicOfOneCaptureGetsItsOwnEntry(): void
    {
        $sine = array_map(static fn (int $i): float => 0.5 * sin(2 * M_PI * 1000 * $i / 48000), range(0, 8191));
        $quarter = array_map(static fn (float $v): float => 0.25 * $v, $sine);
        WavWriter::write($this->directory.'/live.wav', [$sine, $quarter, $sine, $sine]);
        $this->state(1, 4, ['mics' => [1, 2, 3]]);
        $analyzer = new Analyzer($this->directory);

        $frame = $analyzer->step();
        $status = $analyzer->status();

        self::assertIsArray($frame);
        self::assertSame([1, 2, 3], array_column($frame['mics'], 'input'));
        self::assertSame($frame['mics'][0]['ref'], $frame['mics'][2]['ref'], 'one reference window for equal delays');
        self::assertEqualsWithDelta(12.04, $frame['mics'][0]['rms'] - $frame['mics'][1]['rms'], 0.15, 'rms is rounded to 0.1 dB');
        self::assertSame([1, 2, 3], $status['mics']);
        self::assertSame(1, $status['mic']);
    }

    public function testEachMicHasItsOwnDelayLineAndSearch(): void
    {
        $frames = DelaySearch::SPAN + DelaySearch::RANGE + 8192;
        mt_srand(11);
        $noise = [];
        for ($i = 0; $i < $frames; ++$i) {
            $noise[] = mt_rand(-1000, 1000) / 4000;
        }
        $late = static fn (int $delay): array => array_merge(array_fill(0, $delay, 0.0), \array_slice($noise, 0, $frames - $delay));
        WavWriter::write($this->directory.'/live.wav', [$late(100), $late(3000), $noise]);
        $this->state(1, 3, ['mics' => [1, 2]]);
        $analyzer = new Analyzer($this->directory);

        $first = $analyzer->step(1);
        $second = $analyzer->step(1 + DelaySearch::EVERY);
        file_put_contents($this->directory.'/settings.json', json_encode(['delays' => [1 => 100, 2 => 3000]]));
        $aligned = $analyzer->step(2 + DelaySearch::EVERY);

        self::assertIsArray($first);
        self::assertSame([100, null], array_column($first['mics'], 'delay'), 'the first search finds the first mic');
        self::assertIsArray($second);
        self::assertSame([100, 3000], array_column($second['mics'], 'delay'), 'the next search the next mic, the first stays');
        self::assertIsArray($aligned);
        self::assertSame([1 => 100, 2 => 3000], $aligned['settings']['delays']);
        self::assertGreaterThan(0.95, min([1.0, ...self::coherence($aligned, 0)]));
        self::assertGreaterThan(0.95, min([1.0, ...self::coherence($aligned, 1)]));
    }

    public function testDelaysPerInputAreChecked(): void
    {
        self::assertSame([2 => 5, 3 => 0], Analyzer::settings(['delays' => [3 => 0, 2 => 5]])['delays']);
        $this->expectException(\InvalidArgumentException::class);
        Analyzer::settings(['delays' => [0 => 5]]);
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
        self::assertSame([2], $status['mics']);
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

        $status = $analyzer->select($first, [2]);
        self::assertSame(['source' => $first, 'mics' => [2]], $status['selected']);
        self::assertNull($status['reference']);
        self::assertCount(2, $status['takes']);
        self::assertSame([1, 2], $analyzer->select($first)['mics'], 'without mics every mic of the take');

        $this->expectException(\InvalidArgumentException::class);
        $analyzer->select($first, [3]);
    }

    public function testATakeShowsAllItsMicsWithoutItsReference(): void
    {
        $analyzer = new Analyzer($this->directory);
        $analyzer->setFollow(true);

        $analyzer->follow($this->take(4), 'hw:take', [1, 2, 4, 3], 4);
        $status = $analyzer->status();

        self::assertSame([1, 2, 3], $status['mics']);
        self::assertSame(4, $status['reference']);
        $frame = $analyzer->step();
        self::assertIsArray($frame);
        self::assertSame([1, 2, 3], array_column($frame['mics'], 'input'));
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
     * A state.json as written before 1.69.0, with a single mic; $extra may add mics.
     *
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
