<?php

namespace App\Tests\Dcx;

use App\Bridge\BridgeException;
use App\Dcx\Dcx;
use App\Dcx\DcxBridge;
use App\Dcx\DcxException;
use App\Dcx\DcxState;
use App\Protocol\Scale;
use App\Tuning\DspSet;
use PHPUnit\Framework\TestCase;

/**
 * The DCX2496 in the 8x8 output schema, as a further DSP of a tuning session.
 */
final class DcxBridgeTest extends TestCase
{
    private FakePort $port;
    private DcxBridge $bridge;

    protected function setUp(): void
    {
        $this->port = new FakePort(FieldState::state());
        $this->bridge = new DcxBridge(new Dcx($this->port, 0, 0.05, 3, 0.0));
    }

    public function testStateInTheOutputSchemaOfThe8x8(): void
    {
        $state = $this->bridge->request('state');

        self::assertCount(6, $state['outputs']);
        $out2 = $state['outputs'][1];
        self::assertSame(Scale::GAIN_UNITY, $out2['gain']);
        self::assertTrue($out2['mute']);
        self::assertFalse($out2['phase']);
        self::assertSame(Scale::msToSamples(2232 / 343.42), $out2['delay']);
        self::assertSame(['freq' => Scale::hzToIndex(2510), 'slope' => 8], $out2['hpf']);
        self::assertSame(0, $out2['lpf']['slope']);
        self::assertFalse($out2['eq_bypass']);
        self::assertSame([false, false, true], array_column(\array_slice($out2['peq'], 0, 3), 'bypass'));
        self::assertSame(Scale::dbToPeqGain(-2), $out2['peq'][1]['gain']);
        self::assertSame(2, $state['outputs'][2]['route'], 'OUT3 takes input B');
        self::assertSame(FieldState::state()->hash(), $state['dcx']['sha256']);
        self::assertSame(bin2hex(FieldState::state()->part(1)), $state['dcx']['parts'][1]);
    }

    public function testHistoryWritesGainMutePolarityAndDelay(): void
    {
        $now = $this->bridge->request('state')['outputs'][0];

        $this->bridge->request('history', ['changes' => [
            ['path' => 'outputs.0.gain', 'before' => $now['gain'], 'after' => Scale::dbToGain(-4.5)],
            ['path' => 'outputs.0.mute', 'before' => true, 'after' => false],
            ['path' => 'outputs.0.phase', 'before' => false, 'after' => true],
            ['path' => 'outputs.0.delay', 'before' => $now['delay'], 'after' => 480],
        ]]);

        $after = $this->bridge->request('state')['outputs'][0];
        self::assertSame([Scale::dbToGain(-4.5), false, true, 480], [$after['gain'], $after['mute'], $after['phase'], $after['delay']]);
        self::assertSame(-4.5, $this->port->state->value(5, 2));
        self::assertSame('Inverted', $this->port->state->value(5, 73));
    }

    public function testLongDelaysUseTheLongDelay(): void
    {
        $this->bridge->request('history', ['changes' => [
            ['path' => 'outputs.4.delay', 'before' => 0, 'after' => Scale::msToSamples(100.0)],
        ]]);

        self::assertGreaterThan(0, $this->port->state->value(9, 5));
        self::assertSame(Scale::msToSamples(100.0), $this->bridge->request('state')['outputs'][4]['delay']);
    }

    public function testCrossoverAndPeq(): void
    {
        $this->bridge->request('history', ['changes' => [
            ['path' => 'outputs.4.lpf.slope', 'before' => 0, 'after' => 10],
            ['path' => 'outputs.4.lpf.freq', 'before' => Scale::hzToIndex(20), 'after' => Scale::hzToIndex(120)],
            ['path' => 'outputs.4.peq.0.freq', 'before' => Scale::hzToIndex(20), 'after' => Scale::hzToIndex(63)],
            ['path' => 'outputs.4.peq.0.gain', 'before' => Scale::PEQ_GAIN_UNITY, 'after' => Scale::dbToPeqGain(-6)],
            ['path' => 'outputs.4.peq.0.bypass', 'before' => true, 'after' => false],
        ]]);

        $values = $this->port->state->toArray()['outputs'][5];
        self::assertSame('lr24', $values['lowpass_filter']);
        self::assertEqualsWithDelta(120, $values['lowpass_frequency'], 2.0, 'the 8x8 index lands on the nearest DCX frequency');
        self::assertSame(1, (int) $values['eq_number']);
        self::assertSame(-6.0, $values['eqs'][1]['gain']);
        self::assertEqualsWithDelta(63, $values['eqs'][1]['frequency'], 1.5);
    }

    public function testConflictRefusesEverything(): void
    {
        try {
            $this->bridge->request('history', ['changes' => [
                ['path' => 'outputs.0.phase', 'before' => false, 'after' => true],
                ['path' => 'outputs.0.mute', 'before' => false, 'after' => true],
            ]]);
            self::fail('expected a conflict');
        } catch (BridgeException $e) {
            self::assertSame(409, $e->getCode());
        }

        self::assertSame([], $this->port->sent(0x20));
    }

    public function testUnmappableChangesAreRefused(): void
    {
        foreach ([
            ['outputs.0.comp.ratio', 0, 3],
            ['outputs.0.hpf.slope', 8, 2],
            ['outputs.0.peq.0.type', 1, 5],
        ] as [$path, $before, $after]) {
            try {
                $this->bridge->request('history', ['changes' => [['path' => $path, 'before' => $before, 'after' => $after]]]);
                self::fail('expected a refusal of '.$path);
            } catch (BridgeException $e) {
                self::assertContains($e->getCode(), [400, 409], $path);
            }
        }
    }

    public function testAWriteTheDeviceIgnoresIsABadGateway(): void
    {
        $this->port->ignored = ['5:3'];

        try {
            $this->bridge->request('history', ['changes' => [['path' => 'outputs.0.mute', 'before' => true, 'after' => false]]]);
            self::fail('expected a mismatch');
        } catch (BridgeException $e) {
            self::assertSame(502, $e->getCode());
        }
    }

    public function testOnlyTheLastEqsCanBeBypassed(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        // OUT2 runs EQs 1 and 2; bypassing EQ 1 alone leaves a gap
        DcxBridge::translate(FieldState::state(), ['outputs.1.peq.0.bypass' => true]);
    }

    public function testStatusPingsTheDevice(): void
    {
        $status = $this->bridge->request('status');

        self::assertTrue($status['connected']);
        self::assertSame(0, $status['queued']);
        self::assertNull($status['resync']);
        self::assertSame(-40, $status['levels']['outputs'][1]['level']);
    }

    /**
     * A DspSet with a DCX2496 as DSP 2: its outputs sit at 16..21 of the merged state, and a merged change lands on it.
     */
    public function testJoinsADspSet(): void
    {
        $primary = new class implements \App\Bridge\BridgeApi {
            public function request(string $op, array $params = []): mixed
            {
                return match ($op) {
                    'state' => ['outputs' => array_fill(0, 8, ['gain' => Scale::GAIN_UNITY])],
                    default => ['queued' => 0, 'resync' => null],
                };
            }
        };
        $set = new DspSet([$primary, $this->bridge]);

        $state = $set->request('state');
        $set->request('history', ['changes' => [['path' => 'outputs.17.mute', 'before' => true, 'after' => false]]]);

        self::assertTrue($state['outputs'][17]['mute']);
        self::assertFalse($this->port->state->value(6, 3));
        self::assertSame($this->bridge, $set->device(2));
    }

    public function testAWriteThatDoesNotReadBackIsUndoneNatively(): void
    {
        $before = $this->port->state;
        $this->port->ignored = ['5:2'];

        try {
            $this->bridge->request('history', ['changes' => [
                ['path' => 'outputs.0.mute', 'before' => true, 'after' => false],
                ['path' => 'outputs.1.phase', 'before' => false, 'after' => true],
                ['path' => 'outputs.0.gain', 'before' => Scale::GAIN_UNITY, 'after' => Scale::dbToGain(-3.0)],
            ]]);
            self::fail('The ignored gain must throw.');
        } catch (BridgeException $e) {
            self::assertSame(502, $e->getCode());
            self::assertStringContainsString('The values before the write are back.', $e->getMessage());
        }
        self::assertSame($before->hash(), $this->port->state->hash(), 'Out2 phase written, then put back');
    }

    /**
     * +15 dB reads as +12 dB in the 8x8 schema; the native revert puts the device's own value back.
     */
    public function testRevertNativeRestoresWhatTheSchemaLoses(): void
    {
        $backup = $this->port->state->with(5, 2, DcxState::toRaw(5, 2, 15.0))->with(6, 67, DcxState::toRaw(6, 67, 2510.0));
        $primary = new class implements \App\Bridge\BridgeApi {
            public function request(string $op, array $params = []): mixed
            {
                return ['queued' => 0, 'resync' => null];
            }
        };
        $set = new DspSet([$primary, $this->bridge]);

        $result = $set->revertNative(['outputs.3.gain', 'outputs.16.gain', 'outputs.17.hpf.freq'], static fn (int $dsp): DcxState => $backup);

        self::assertSame(['outputs.3.gain'], $result['rest']);
        self::assertSame([['path' => 'dsp2:out1.gain', 'before' => 0.0, 'after' => 15.0]], $result['native'], 'the unchanged frequency is not written');
        self::assertSame(15.0, $this->port->state->value(5, 2));
    }

    /**
     * A revert that fails leaves no output muted that played before it.
     */
    public function testAFailedRevertPutsTheStateBeforeItBack(): void
    {
        $before = $this->port->state = $this->port->state->with(5, 3, 0)->with(6, 3, 0);
        $this->port->ignored = ['5:2'];

        try {
            $this->bridge->revert($before->with(5, 2, 100)->with(6, 73, 1), ['outputs.0.gain', 'outputs.1.phase']);
            self::fail('The ignored gain must throw.');
        } catch (DcxException $e) {
            self::assertStringContainsString('The values before the write are back.', $e->getMessage());
        }
        self::assertSame([], $this->port->state->diff($before));
    }

    /**
     * Every parameter translate() writes for a path is one that revert() puts back.
     */
    public function testAddressesCoverWhatTranslateWrites(): void
    {
        $state = FieldState::state();
        $values = [
            'gain' => Scale::dbToGain(-3.0), 'mute' => false, 'phase' => true, 'eq_bypass' => true, 'delay' => 480,
            'hpf.freq' => 100, 'lpf.freq' => 200, 'hpf.slope' => 10, 'lpf.slope' => 8,
            'peq.2.gain' => 10, 'peq.2.freq' => 100, 'peq.2.q' => 20, 'peq.2.type' => 1, 'peq.8.bypass' => true,
        ];
        foreach ($values as $field => $value) {
            $path = 'outputs.2.'.$field;
            $written = array_map(static fn (array $c): array => [$c[0], $c[1]], DcxBridge::translate($state, [$path => $value]));

            self::assertSame([], array_diff(array_map('json_encode', $written), array_map('json_encode', DcxBridge::addresses($path))), $path);
        }
    }

    public function testDspSetBuildsTheDcxFromTheRig(): void
    {
        $set = DspSet::fromRig(new \App\Bridge\BridgeClient('/nonexistent.sock'), ['dsps' => [['dcx' => '/dev/ttyUSB7', 'id' => 0]]]);

        self::assertInstanceOf(DspSet::class, $set);
        $dcx = $set->device(2);
        self::assertInstanceOf(DcxBridge::class, $dcx);
        self::assertSame('/dev/ttyUSB7', $dcx->dcx()->port()->describe());
    }

    public function testTuneTakesTheDcxAsDsp(): void
    {
        $command = new \ReflectionClass(\App\Command\TuneCommand::class);
        $definition = new \Symfony\Component\Console\Input\InputDefinition([
            new \Symfony\Component\Console\Input\InputOption('dsp', null, \Symfony\Component\Console\Input\InputOption::VALUE_REQUIRED | \Symfony\Component\Console\Input\InputOption::VALUE_IS_ARRAY),
        ]);
        $input = new \Symfony\Component\Console\Input\ArrayInput(['--dsp' => ['var/rack2.sock,8', 'dcx:/dev/ttyUSB0', 'dcx:/dev/ttyUSB1,3']], $definition);

        $dsps = $command->getMethod('dsps')->invoke(null, $input);

        self::assertSame(['dcx' => '/dev/ttyUSB0', 'id' => 0], $dsps['dsps'][1]);
        self::assertSame(['dcx' => '/dev/ttyUSB1', 'id' => 3], $dsps['dsps'][2]);
        self::assertSame('var/rack2.sock', $dsps['dsps'][0]['socket']);
    }

    public function testValuesRoundTripThroughTheSchema(): void
    {
        $state = FieldState::build(['out6.gain' => -7.3, 'out6.lowpass_filter' => 'bes12', 'out6.lowpass_frequency' => 80]);
        $schema = DcxBridge::bridgeState($state)['outputs'][5];

        $changes = DcxBridge::translate($state, ['outputs.5.gain' => $schema['gain'], 'outputs.5.lpf.slope' => $schema['lpf']['slope'], 'outputs.5.lpf.freq' => $schema['lpf']['freq']]);

        foreach ($changes as [$channel, $param, $raw]) {
            self::assertSame($state->raw($channel, $param), $raw, DcxState::path($channel, $param));
        }
    }
}
