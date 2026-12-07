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

        $rig = new DeviceRig($client, new FakeRecorderFactory(), $this->directory, 'default', 1, 2, self::REFERENCE, settle: 0.0);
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
}
