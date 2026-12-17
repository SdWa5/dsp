<?php

namespace App\Tests\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\HistoryPatch;
use App\Filter\Chain;
use App\Measurement\Polarity;
use App\Protocol\Scale;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeRecorderFactory;
use App\Tests\Support\Signals;
use App\Tuning\DeviceRig;
use App\Tuning\Settle;
use App\Tuning\Shot;
use App\Tuning\TakeSet;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The device rig on the simulated device. The fake recorder records the reference loopback on input 2 and, on
 * input 1, the same noise through the filters of the output that plays alone at that moment.
 */
final class DeviceRigTest extends TestCase
{
    private const REFERENCE = 15;

    private BridgeProcess $bridge;
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-device-rig-'.bin2hex(random_bytes(4));
        $this->bridge = new BridgeProcess();
    }

    protected function tearDown(): void
    {
        FakeRecorderFactory::$probe = null;
        FakeRecorderFactory::$shape = null;
        $this->bridge->stop();
        (new Filesystem())->remove($this->directory);
    }

    public function testFindsAPlantedDelayAndInversion(): void
    {
        $client = new BridgeClient($this->bridge->socket);
        $state = $client->request('state');
        self::assertIsArray($state);
        $after = ['outputs.3.delay' => 12, 'outputs.3.phase' => true, 'outputs.6.delay' => 0, 'outputs.6.phase' => false];
        foreach ([3, 6] as $i) {
            $after += ["outputs.$i.eq_bypass" => true, "outputs.$i.hpf.slope" => 0, "outputs.$i.lpf.slope" => 0];
        }
        $client->request('history', ['changes' => HistoryPatch::changes($state, $after)]);
        Settle::wait($client);

        $playing = null;
        FakeRecorderFactory::$probe = static function () use ($client, &$playing): void {
            $state = $client->request('state');
            \assert(\is_array($state));
            foreach ($state['outputs'] as $i => $output) {
                if (!$output['mute'] && self::REFERENCE !== 8 + $i) {
                    $playing = $output;
                }
            }
        };
        FakeRecorderFactory::$shape = static function (int $channel, array $samples) use (&$playing): array {
            $noise = Signals::pinkNoise(2 * Scale::SAMPLE_RATE);
            \assert(\is_array($playing));

            return 2 === $channel ? $noise : Signals::filter($noise, Chain::output($playing));
        };

        $rig = new DeviceRig($client, new FakeRecorderFactory(), $this->directory, 'default', [1], 2, self::REFERENCE, settle: 0.0);
        $set = $rig->take([Shot::parse('out7'), Shot::parse('out4')], 'bench');

        self::assertEqualsWithDelta(0.0, $set->transfers[0]->delay ?? 99.0, 0.1);
        self::assertEqualsWithDelta(12.0, $set->transfers[1]->delay ?? 99.0, 0.1);
        self::assertSame(Polarity::Normal, $set->transfers[0]->polarity);
        self::assertSame(Polarity::Inverted, $set->transfers[1]->polarity);
        self::assertFileExists($this->directory.'/bench.json');
        $restored = $client->request('state');
        self::assertIsArray($restored);
        self::assertTrue($restored['outputs'][3]['phase']);
        self::assertTrue($restored['outputs'][7]['mute']);
    }

    public function testRecordsEveryMicAgainstTheOneReference(): void
    {
        $client = new BridgeClient($this->bridge->socket);
        $state = $client->request('state');
        self::assertIsArray($state);
        $after = ['outputs.3.delay' => 12];
        foreach ([3, 6] as $i) {
            $after += ["outputs.$i.eq_bypass" => true, "outputs.$i.hpf.slope" => 0, "outputs.$i.lpf.slope" => 0];
        }
        $client->request('history', ['changes' => HistoryPatch::changes($state, $after)]);
        Settle::wait($client);
        $playing = null;
        FakeRecorderFactory::$probe = static function () use ($client, &$playing): void {
            $state = $client->request('state');
            \assert(\is_array($state));
            foreach ($state['outputs'] as $i => $output) {
                if (!$output['mute'] && self::REFERENCE !== 8 + $i) {
                    $playing = $output;
                }
            }
        };
        // Inputs 1 to 3 are mics, mic 2 6 dB lower and mic 3 inverted; input 4 is the reference
        FakeRecorderFactory::$shape = static function (int $channel, array $samples) use (&$playing): array {
            $noise = Signals::pinkNoise(2 * Scale::SAMPLE_RATE);
            \assert(\is_array($playing));
            $heard = Signals::filter($noise, Chain::output($playing));

            return match ($channel) {
                4 => $noise,
                2 => array_map(static fn (float $x): float => 0.5 * $x, $heard),
                3 => array_map(static fn (float $x): float => -$x, $heard),
                default => $heard,
            };
        };
        $lines = [];

        $rig = new DeviceRig($client, new FakeRecorderFactory(), $this->directory, 'default', [1, 2, 3], 4, self::REFERENCE, settle: 0.0);
        $set = $rig->take([Shot::parse('out7'), Shot::parse('out4')], 'three', static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertStringContainsString('recording inputs 1, 2, 3 against input 4', $lines[0]);
        self::assertSame(3, $set->micCount());
        self::assertSame([1, 2, 3], $set->inputs);
        foreach ([0, 1, 2] as $m) {
            self::assertEqualsWithDelta(12.0, $set->forMic($m)->transfers[1]->delay ?? 99.0, 0.1);
        }
        self::assertSame(Polarity::Normal, $set->transfers[1]->polarity);
        self::assertSame(Polarity::Inverted, $set->forMic(2)->transfers[1]->polarity);
        self::assertEqualsWithDelta(-6.02, $set->forMic(1)->levels[0]->rms - $set->levels[0]->rms, 0.05);
        $read = TakeSet::read($this->directory.'/three.json');
        self::assertSame(3, $read->micCount());
        self::assertSame(Polarity::Inverted, $read->forMic(2)->transfers[1]->polarity);
        $json = json_decode((string) file_get_contents($this->directory.'/three.json'), true);
        self::assertIsArray($json);
        self::assertSame(1, $json['mic_channel']);
        self::assertSame([1, 2, 3], $json['mic_channels']);
    }

    public function testAReferenceInputIsRefusedAsAMic(): void
    {
        $client = new BridgeClient($this->bridge->socket);
        $configs = [
            'mic channel' => [[1, 3], [], []],
            'mic map' => [[1], [11 => 3], []],
            'mic map onto DSP 2' => [[1], [11 => 5], [2 => [5, self::REFERENCE]]],
        ];
        foreach ($configs as $case => [$mics, $micMap, $references]) {
            try {
                $rig = new DeviceRig($client, new FakeRecorderFactory(), $this->directory, 'default', $mics, 3, self::REFERENCE, settle: 0.0, micMap: $micMap, references: $references);
                $rig->take([Shot::parse('out1'), Shot::parse('out4')], str_replace(' ', '-', $case));
                self::fail(\sprintf('The %s on a reference input was not refused.', $case));
            } catch (\InvalidArgumentException $e) {
                self::assertStringEndsWith('records a reference loopback, so it cannot record a mic.', $e->getMessage(), $case);
            }
        }
    }

    public function testAMappedOutputRecordsOneMicPerShot(): void
    {
        $client = new BridgeClient($this->bridge->socket);
        $rig = new DeviceRig($client, new FakeRecorderFactory(), $this->directory, 'default', [1, 2], 3, self::REFERENCE, settle: 0.0, micMap: [11 => 2]);

        $set = $rig->take([Shot::parse('out1'), Shot::parse('out4')], 'mapped');

        self::assertSame(1, $set->micCount());
        self::assertContains('A shot plays an output of --mic-map, so this take records one mic per shot instead of inputs 1, 2.', $set->warnings);
    }
}
