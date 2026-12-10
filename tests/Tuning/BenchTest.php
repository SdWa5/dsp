<?php

namespace App\Tests\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\HistoryPatch;
use App\Filter\Chain;
use App\Measurement\RecorderFactory;
use App\Protocol\Channel;
use App\Protocol\Scale;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeDuplex;
use App\Tests\Support\FakeRecorderFactory;
use App\Tests\Support\Signals;
use App\Tuning\Bench;
use App\Tuning\RigFactory;
use App\Tuning\Settle;
use App\Tuning\Tuning;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * The bench runner on the simulated device with the van cabling: Out7 into input 5, Out5 into input 7 and Out6 into
 * the reference input 6. The fake recorder records the reference as noise and every other input as the same noise
 * through the filters of the output that plays at that moment.
 */
final class BenchTest extends TestCase
{
    private const REFERENCE_INPUT = 6;
    private const B_INPUT = 7;

    private BridgeProcess $bridge;
    private BridgeClient $client;
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-bench-'.bin2hex(random_bytes(4));
        $this->bridge = new BridgeProcess();
        $this->client = new BridgeClient($this->bridge->socket);
        // The demo preset links Out5 with the reference Out6, which DeviceRig refuses
        $state = $this->client->request('state');
        self::assertIsArray($state);
        $this->client->request('history', ['changes' => HistoryPatch::changes($state, ['outputs.4.link' => 1 << 4, 'outputs.5.link' => 1 << 5])]);
        Settle::wait($this->client);
    }

    protected function tearDown(): void
    {
        FakeRecorderFactory::$probe = null;
        FakeRecorderFactory::$shape = null;
        $this->bridge->stop();
        (new Filesystem())->remove($this->directory);
    }

    public function testAllChecksPassAndTheDeviceIsBack(): void
    {
        $this->loopbacks();
        $start = $this->client->request('config');

        $result = $this->bench(self::crash(...), function (string $directory): string {
            file_put_contents($directory.'/shapes.json', json_encode(['cases' => [['fit' => ['fits' => true]], ['fit' => ['fits' => true]]]], \JSON_THROW_ON_ERROR));

            return $directory.'/shapes.json';
        })->run();

        self::assertSame([], array_values(array_filter($result['rows'], static fn (array $row): bool => true !== $row['pass'])), Bench::markdown($result['rows'], 'Rows that did not pass'));
        self::assertSame(['B0 raw config', 'B1 Out7', 'B1 Out5', 'B1 delay', 'B2 plant', 'B2 polarity', 'B2 delay', 'B3 align', 'B3 changes', 'B3 apply', 'B3 sum', 'B4 config back', 'B5 crash', 'B5 recover', 'B5 config back', 'B6 filter shapes'], array_column($result['rows'], 'check'));
        self::assertSame([], $result['warnings']);
        self::assertSame($start, $this->client->request('config'));
        self::assertFileExists($this->directory.'/before.bin');
        self::assertFileDoesNotExist($this->directory.'/'.Tuning::SESSION);
    }

    public function testAFailureStopsTheRunAndPutsTheDeviceBack(): void
    {
        $this->loopbacks(invertB: true);
        $start = $this->client->request('config');

        $result = $this->bench(static fn () => self::fail('B5 must not run.'), null)->run();

        self::assertSame(['B0 raw config', 'B1 Out7', 'B1 Out5', 'B1 delay'], array_column($result['rows'], 'check'));
        self::assertTrue($result['rows'][1]['pass']);
        self::assertFalse($result['rows'][2]['pass']);
        self::assertStringStartsWith('inverted', $result['rows'][2]['measured']);
        self::assertFalse(Bench::passed($result['rows']));
        self::assertSame([], $result['warnings']);
        self::assertSame($start, $this->client->request('config'));
        self::assertFileDoesNotExist($this->directory.'/'.Tuning::SESSION);
    }

    public function testMarkdown(): void
    {
        $rows = [
            ['check' => 'B0 raw config', 'pass' => true, 'measured' => '1277 bytes', 'limit' => 'read'],
            ['check' => 'B1 Out7', 'pass' => false, 'measured' => 'inverted', 'limit' => 'normal'],
            ['check' => 'B6 filter shapes', 'pass' => null, 'measured' => 'skipped', 'limit' => '–'],
        ];

        self::assertSame(<<<'MD'
            Bench

            | Check | Result | Measured | Limit |
            |---|---|---|---|
            | B0 raw config | ✅ | 1277 bytes | read |
            | B1 Out7 | ❌ | inverted | normal |
            | B6 filter shapes | – | skipped | – |

            Stopped at B1 Out7.

            - Revert failed: gone

            MD, Bench::markdown($rows, 'Bench', ['Revert failed: gone']));
        self::assertTrue(Bench::passed([$rows[0], $rows[2]]));
    }

    private function bench(\Closure $crash, ?\Closure $shapes): Bench
    {
        $rig = ['rig' => 'device', 'capture' => 'default', 'mic_channel' => 5, 'mic_map' => ['out7' => 5, 'out5' => self::B_INPUT], 'reference_input' => self::REFERENCE_INPUT, 'reference_output' => 'out6', 'trim' => -20.0, 'settle' => 0.0];
        $rigs = new RigFactory(new FakeDuplex(new RecorderFactory()), null, new FakeRecorderFactory());

        return new Bench($this->client, new Tuning($this->client, $this->directory, $rigs), $this->directory, $rig, Channel::parse('out7'), Channel::parse('out5'), $crash, $shapes);
    }

    /**
     * Records each input as the noise through the output that plays alone; with $invertB, input 7 also inverted.
     */
    private function loopbacks(bool $invertB = false): void
    {
        $client = $this->client;
        $playing = null;
        FakeRecorderFactory::$probe = static function () use ($client, &$playing): void {
            $state = $client->request('state');
            \assert(\is_array($state));
            foreach ($state['outputs'] as $i => $output) {
                if (!$output['mute'] && Channel::parse('out6') !== 8 + $i) {
                    $playing = $output;
                }
            }
        };
        FakeRecorderFactory::$shape = static function (int $channel, array $samples) use (&$playing, $invertB): array {
            $noise = Signals::pinkNoise(2 * Scale::SAMPLE_RATE);
            if (self::REFERENCE_INPUT === $channel) {
                return $noise;
            }
            \assert(\is_array($playing));
            $through = Signals::filter($noise, Chain::output($playing));

            return $invertB && self::B_INPUT === $channel ? array_map(static fn (float $x): float => -$x, $through) : $through;
        };
    }

    private static function crash(string $socket, string $directory): void
    {
        $process = new Process(['php', 'tests/Support/crashing-measure.php', $socket], \dirname(__DIR__, 2));
        try {
            $process->run();
            self::fail('The take did not crash: '.$process->getErrorOutput());
        } catch (ProcessSignaledException $e) {
            self::assertSame(\SIGKILL, $e->getSignal());
        }
    }
}
