<?php

namespace App\Tests\Measurement;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Measurement\FileLock;
use App\Measurement\Levels;
use App\Measurement\MeasurePlan;
use App\Measurement\Measurer;
use App\Measurement\Playback;
use App\Measurement\Spectrum;
use App\Measurement\TransferFunction;
use App\Measurement\WavReader;
use App\Protocol\Channel;
use App\Protocol\Scale;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeRecorderFactory;
use App\Tests\Support\ScriptedBridge;
use App\Tests\Support\Signals;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MeasurerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/measurer-'.bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        FakeRecorderFactory::$shape = null;
        (new Filesystem())->remove($this->directory);
    }

    /**
     * @param non-empty-list<int> $channels
     */
    private static function plan(array $channels, ?int $referenceInput, float $trim = -10.0, bool $allowBoost = false): MeasurePlan
    {
        return new MeasurePlan([Channel::output(7)], $trim, Channel::output(8), 'pink', 2, 0.0, 0.0, 'default', $channels, $referenceInput, $allowBoost);
    }

    public function testTheReferenceInputIsRecordedToo(): void
    {
        self::assertSame([1, 2, 6], self::plan([1, 2], 6)->channels);
        self::assertSame([1, 2], self::plan([1, 2], 6)->mics());
        self::assertSame([6, 1], self::plan([6, 1], 6)->channels);
        self::assertSame([1, 2], self::plan([1, 2], null)->mics());

        $this->expectExceptionMessage('--reference=6 must be one of at least two recorded channels, got 6.');
        self::plan([6], 6);
    }

    public function testABoostNeedsLeave(): void
    {
        self::assertSame(3.0, self::plan([1], null, 3.0, true)->trim);

        $this->expectExceptionMessage('A positive --trim needs --allow-boost.');
        self::plan([1], null, 3.0);
    }

    public function testTheStateIsReadUnderTheLock(): void
    {
        $bridge = new ScriptedBridge();
        try {
            $lock = FileLock::acquire(Playback::lockPath($bridge->socket), 'busy');
            try {
                (new Measurer(new FakeRecorderFactory()))->take(new Playback($bridge->client()), $bridge->client(), self::plan([1], null), $this->directory.'/take.wav');
                self::fail('Took beside another take.');
            } catch (BridgeException $e) {
                self::assertSame(409, $e->getCode());
            } finally {
                fclose($lock);
            }
            self::assertSame([], $bridge->ops());
            self::assertFileDoesNotExist($this->directory.'/take.wav');
        } finally {
            $bridge->stop();
        }
    }

    public function testTheTakeKeepsTheStateBeforeIt(): void
    {
        $process = new BridgeProcess();
        try {
            $bridge = new BridgeClient($process->socket);
            $before = $bridge->request('state');
            $planned = 0;
            $plan = self::plan([1], 2);
            $wav = $this->directory.'/take.wav';
            $measurer = new Measurer(new FakeRecorderFactory());
            $meta = $measurer->take(new Playback($bridge), $bridge, $plan, $wav, static function () use (&$planned): void { ++$planned; });

            self::assertSame(1, $planned);
            self::assertSame($before, $meta['state']);
            self::assertSame($before, $bridge->request('state'));
            $json = Measurer::json($wav, $meta, $measurer->analyse($wav, $plan, []), [], null, $plan->referenceInput);
            self::assertSame(['wav', 'time', 'device', 'signal', 'played', 'reference', 'solo', 'gains', 'notes', 'warnings', 'seconds', 'settle', 'fade', 'state', 'relative', 'reference_input', 'channels'], array_keys($json));
            self::assertSame(2, $json['reference_input']);
        } finally {
            $process->stop();
        }
    }

    public function testOneMicAtATimeGivesTheSameResults(): void
    {
        FakeRecorderFactory::$shape = static fn (int $channel, array $samples): array => array_values(array_map(static fn (float $x): float => $x * (3 === $channel ? 0.5 : 0.25), $samples));
        $wav = $this->directory.'/take.wav';
        (new FakeRecorderFactory())->create('default', 3)->record(2, $wav);

        $result = (new Measurer())->analyse($wav, self::plan([1, 3], 2), []);

        $samples = [];
        foreach ([1, 3, 2] as $channel) {
            $samples[$channel] = \array_slice(WavReader::read($wav, $channel)['samples'], (int) round(Scale::SAMPLE_RATE * 0.1));
        }
        self::assertNull($result['warning']);
        self::assertSame([1, 3, 2], array_keys($result['analysis']));
        self::assertSame([1, 3], array_keys($result['transfers']));
        foreach ($samples as $channel => $list) {
            self::assertEquals(Levels::of($list), $result['analysis'][$channel]['levels']);
            self::assertEquals((new Spectrum(65536))->bands($list, Scale::SAMPLE_RATE), $result['analysis'][$channel]['bands']);
        }
        foreach ($result['transfers'] as $channel => $transfer) {
            self::assertEquals((new TransferFunction())->analyse($samples[2], $samples[$channel], Scale::SAMPLE_RATE), $transfer);
        }
    }

    public function testASilentReferenceLeavesTheLevels(): void
    {
        $wav = $this->directory.'/take.wav';
        file_put_contents($wav, Signals::wav([Signals::sine(1000.0, 2 * Scale::SAMPLE_RATE, 0.5), array_fill(0, 2 * Scale::SAMPLE_RATE, 0.0)], 24));

        $result = (new Measurer())->analyse($wav, self::plan([1], 2), []);

        self::assertSame('No transfer function against input 2. The reference is silent.', $result['warning']);
        self::assertSame([], $result['transfers']);
        self::assertSame([1, 2], array_keys($result['analysis']));
    }
}
