<?php

namespace App\Tests\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Measurement\Polarity;
use App\Measurement\RecorderFactory;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeDuplex;
use App\Tests\Support\ScriptedBridge;
use App\Tests\Support\TuningBase;
use App\Tuning\LaptopRig;
use App\Tuning\Shot;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The laptop rig on the simulated device, with FakeDuplex as the room: Out1 on the left channel arrives after
 * 140 samples, Out2 on the right after 152.5.
 */
final class LaptopRigTest extends TestCase
{
    private ?BridgeProcess $bridge = null;
    private ?ScriptedBridge $scripted = null;
    private string $directory;

    protected function setUp(): void
    {
        FakeDuplex::reset();
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-tuning-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        FakeDuplex::reset();
        $this->bridge?->stop();
        $this->scripted?->stop();
        (new Filesystem())->remove($this->directory);
    }

    private function rig(BridgeClient $client): LaptopRig
    {
        return new LaptopRig($client, new FakeDuplex(new RecorderFactory()), $this->directory, 'default', 'default');
    }

    private function demo(): BridgeClient
    {
        $this->bridge = new BridgeProcess();
        $client = new BridgeClient($this->bridge->socket);
        TuningBase::apply($client);

        return $client;
    }

    public function testMeasuresTheRelativeDelayAndPolarityOfTheShots(): void
    {
        FakeDuplex::$signs[2] = -1;
        $set = $this->rig($this->demo())->take([Shot::parse('out1'), Shot::parse('out2')], 'pair');

        self::assertEqualsWithDelta(12.5, $set->relativeDelayMs(1) * 48, 0.05);
        self::assertSame(Polarity::Normal, $set->transfers[0]->polarity);
        self::assertSame(Polarity::Inverted, $set->transfers[1]->polarity);
        self::assertSame([], $set->warnings);
        $json = json_decode((string) file_get_contents($this->directory.'/pair.json'), true);
        self::assertIsArray($json);
        self::assertSame('laptop', $json['rig']);
        self::assertCount(2, $json['shots']);
        self::assertSame(280, $json['settings']['out1']['gain']);
        self::assertFileExists($this->directory.'/pair.wav');
    }

    public function testDrawsAFreshSeedPerTakeUnlessOneIsGiven(): void
    {
        $client = $this->demo();
        $rig = $this->rig($client);
        $rig->take([Shot::parse('out1')], 'a');
        $rig->take([Shot::parse('out1')], 'b');
        $seeds = array_map(fn (string $name): mixed => json_decode((string) file_get_contents($this->directory."/$name.json"), true)['seed'], ['a', 'b']);
        self::assertIsInt($seeds[0]);
        self::assertNotSame($seeds[0], $seeds[1]);

        $fixed = new LaptopRig($client, new FakeDuplex(new RecorderFactory()), $this->directory, 'default', 'default', seed: 5, period: 131072);
        $set = $fixed->take([Shot::parse('out1')], 'c');
        $json = json_decode((string) file_get_contents($this->directory.'/c.json'), true);
        self::assertSame(5, $json['seed']);
        self::assertSame(131072, $json['period']);
        self::assertSame([], $set->warnings);
    }

    public function testRefusesAnOddPeriod(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('65536, 131072, 262144');
        new LaptopRig($this->demo(), new FakeDuplex(new RecorderFactory()), $this->directory, 'default', 'default', period: 100000);
    }

    public function testRetriesAfterAFailedTake(): void
    {
        $duplex = new class(new RecorderFactory()) extends FakeDuplex {
            public int $calls = 0;

            public function run(string $playPath, float $playSeconds, string $playbackDevice, string $captureDevice, int $channels, string $recordPath, ?\Closure $tick = null): string
            {
                if (1 === ++$this->calls) {
                    throw new \RuntimeException('arecord: device busy');
                }

                return parent::run($playPath, $playSeconds, $playbackDevice, $captureDevice, $channels, $recordPath, $tick);
            }
        };
        $rig = new LaptopRig($this->demo(), $duplex, $this->directory, 'default', 'default');
        try {
            $rig->take([Shot::parse('out1')], 'retry');
            self::fail('Expected the first take to fail.');
        } catch (\RuntimeException $e) {
            self::assertSame('arecord: device busy', $e->getMessage());
        }

        $set = $rig->take([Shot::parse('out1')], 'retry');
        self::assertCount(1, $set->transfers);
        self::assertFileExists($this->directory.'/retry.json');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('exists already');
        $rig->take([Shot::parse('out1')], 'retry');
    }

    public function testRefusesAnUnmappedOutput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--map');
        $this->rig($this->demo())->take([Shot::parse('out3')], 'unmapped');
    }

    public function testRefusesARealDevice(): void
    {
        $this->scripted = new ScriptedBridge([['demo' => false]]);
        try {
            $this->rig($this->scripted->client())->take([Shot::parse('out1')], 'real');
            self::fail('Expected a refusal.');
        } catch (BridgeException $e) {
            self::assertSame(409, $e->getCode());
            self::assertStringContainsString('Demo', $e->getMessage());
        }
    }
}
