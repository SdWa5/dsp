<?php

namespace App\Tests\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Bridge\HistoryPatch;
use App\Measurement\RecorderFactory;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeDuplex;
use App\Tests\Support\FakeRecorderFactory;
use App\Tuning\DeviceRig;
use App\Tuning\Dsp;
use App\Tuning\DspSet;
use App\Tuning\RigFactory;
use App\Tuning\Settle;
use App\Tuning\Shot;
use App\Tuning\Tuning;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Two simulated devices, each behind its own bridge, as one merged state.
 */
final class DspSetTest extends TestCase
{
    private BridgeProcess $first;
    private BridgeProcess $second;
    private DspSet $set;

    protected function setUp(): void
    {
        $this->first = new BridgeProcess();
        $this->second = new BridgeProcess();
        $this->set = new DspSet([new BridgeClient($this->first->socket), new BridgeClient($this->second->socket)]);
    }

    protected function tearDown(): void
    {
        $this->first->stop();
        $this->second->stop();
    }

    public function testMergesTheOutputsOfBothDsps(): void
    {
        $state = $this->set->request('state');

        self::assertIsArray($state);
        $index = Dsp::parse('dsp2:out3') - 8;
        self::assertArrayHasKey($index, $state['outputs']);
        self::assertSame(HistoryPatch::get($this->set->device(2)->request('state'), 'outputs.2.delay'), $state['outputs'][$index]['delay']);
    }

    public function testRoutesEachChangeToItsDsp(): void
    {
        $state = $this->set->request('state');
        self::assertIsArray($state);
        $second = 'outputs.'.(Dsp::parse('dsp2:out2') - 8).'.delay';
        $this->set->request('history', ['changes' => HistoryPatch::changes($state, ['outputs.0.delay' => 11, $second => 22])]);
        Settle::wait($this->set);

        self::assertSame(11, HistoryPatch::get($this->set->device(1)->request('state'), 'outputs.0.delay'));
        self::assertSame(22, HistoryPatch::get($this->set->device(2)->request('state'), 'outputs.1.delay'));
        self::assertNotSame(22, HistoryPatch::get($this->set->device(1)->request('state'), 'outputs.1.delay'));
        self::assertSame(22, HistoryPatch::get($this->set->request('state'), $second));
    }

    public function testRouteMapsMergedPaths(): void
    {
        self::assertSame([0, 'outputs.3.gain'], DspSet::route('outputs.3.gain'));
        self::assertSame([1, 'outputs.3.peq.0.freq'], DspSet::route('outputs.19.peq.0.freq'));
        self::assertSame([0, 'inputs.1.gain'], DspSet::route('inputs.1.gain'));
    }

    public function testFromRigKeepsOneBridgeWithoutFurtherDsps(): void
    {
        $primary = new BridgeClient($this->first->socket);

        self::assertSame($primary, DspSet::fromRig($primary, ['rig' => 'device']));
        self::assertInstanceOf(DspSet::class, DspSet::fromRig($primary, ['dsps' => [['socket' => $this->second->socket]]]));
    }

    public function testDeviceRigRefusesAShotOverTwoDsps(): void
    {
        $rig = new DeviceRig($this->set, new FakeRecorderFactory(), sys_get_temp_dir(), 'fake', [1], 2, 15, references: [2 => [2, 15]]);

        $this->expectExceptionMessage('plays on several DSPs');
        $rig->take([Shot::parse('out1,dsp2:out1')], 'cross-'.bin2hex(random_bytes(4)));
    }

    public function testTheLaptopRigRefusesFurtherDsps(): void
    {
        $this->expectExceptionMessage('one DSP only');
        (new RigFactory(new FakeDuplex(new RecorderFactory())))->create(['rig' => 'laptop'], $this->set, sys_get_temp_dir());
    }

    public function testRollsBackEarlierDspsWhenALaterOneRefuses(): void
    {
        $state = $this->set->request('state');
        self::assertIsArray($state);
        $second = 'outputs.'.(Dsp::parse('dsp2:out2') - 8).'.delay';
        $changes = HistoryPatch::changes($state, ['outputs.0.delay' => 11, $second => 22]);
        $before = HistoryPatch::get($state, 'outputs.0.delay');
        $own = $this->set->device(2)->request('state');
        self::assertIsArray($own);
        $this->set->device(2)->request('history', ['changes' => HistoryPatch::changes($own, ['outputs.1.delay' => 5])]);
        Settle::wait($this->set->device(2));

        try {
            $this->set->request('history', ['changes' => $changes]);
            self::fail('DSP 2 should refuse the stale change.');
        } catch (BridgeException $e) {
            self::assertSame(409, $e->getCode());
        }
        Settle::wait($this->set);

        self::assertSame($before, HistoryPatch::get($this->set->device(1)->request('state'), 'outputs.0.delay'));
        self::assertSame(5, HistoryPatch::get($this->set->device(2)->request('state'), 'outputs.1.delay'));
    }

    public function testRefusesGuardsAndRiders(): void
    {
        $this->expectExceptionMessage('plain changes only');
        $this->set->request('history', ['changes' => [], 'riders' => []]);
    }

    public function testStartRefusesAGroupOnAMissingDsp(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-dspset-'.bin2hex(random_bytes(4));
        try {
            $this->expectExceptionMessage('names DSP3 Out1, but the session has 2 DSPs');
            $this->tuning($dir)->start($this->rig(), ['low' => [Dsp::parse('dsp3:out1')]]);
        } finally {
            (new Filesystem())->remove($dir);
        }
    }

    public function testStartWritesAPresetPerDsp(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-dspset-'.bin2hex(random_bytes(4));
        try {
            $session = $this->tuning($dir)->start($this->rig(), ['low' => [8], 'high' => [Dsp::parse('dsp2:out1')]]);

            self::assertFileExists($dir.'/backup-'.$session->id.'-dsp1.json');
            $second = json_decode((string) file_get_contents($dir.'/backup-'.$session->id.'-dsp2.json'), true);
            self::assertIsArray($second);
            self::assertEquals($this->set->device(2)->request('state'), $second['device']);
            self::assertIsArray($second['riders']);
        } finally {
            (new Filesystem())->remove($dir);
        }
    }

    private function tuning(string $dir): Tuning
    {
        return new Tuning(new BridgeClient($this->first->socket), $dir, new RigFactory(new FakeDuplex(new RecorderFactory())));
    }

    /**
     * @return array<string, mixed>
     */
    private function rig(): array
    {
        return ['rig' => 'device', 'capture' => 'fake', 'reference_input' => 2, 'dsps' => [['socket' => $this->second->socket, 'reference_input' => 2]]];
    }
}
