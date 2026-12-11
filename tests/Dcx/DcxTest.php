<?php

namespace App\Tests\Dcx;

use App\Dcx\Dcx;
use App\Dcx\DcxException;
use App\Dcx\DcxState;
use App\Dcx\Frame;
use PHPUnit\Framework\TestCase;

/**
 * Connection, readback, the single operations and restore against the simulated device.
 */
final class DcxTest extends TestCase
{
    public function testSearchFindsTheDevice(): void
    {
        $port = new FakePort(FieldState::neutral(), 'Tecnare');
        $port->noise = "\x00\x13";

        self::assertSame([['id' => 0, 'version' => '1.21', 'name' => 'Tecnare']], $this->dcx($port)->search());
    }

    public function testPingTimesOutOnAnotherId(): void
    {
        $this->expectException(DcxException::class);
        $this->expectExceptionMessage('did not answer a ping');

        (new Dcx(new FakePort(FieldState::neutral()), 1, 0.05))->ping();
    }

    public function testReadIsStableAndSendsTransmitModeFirst(): void
    {
        $port = new FakePort(FieldState::state());

        $state = $this->dcx($port)->read();

        self::assertSame(FieldState::state()->hash(), $state->hash());
        self::assertSame(Frame::TRANSMIT_MODE, Frame::command($port->written[0]));
        self::assertCount(4, $port->sent(Frame::DUMP), 'two parts, read twice');
    }

    public function testReadRetriesUntilTwoReadsAgree(): void
    {
        $port = new FakePort(FieldState::state());
        $port->flickerDumps = 2;

        $state = $this->dcx($port)->read();

        self::assertSame(FieldState::state()->hash(), $state->hash());
    }

    public function testReadGivesUpAfterItsAttempts(): void
    {
        $port = new FakePort(FieldState::state());
        $port->dropDumps = 100;

        $this->expectException(DcxException::class);
        $this->expectExceptionMessage('No stable readback');

        $this->dcx($port)->read();
    }

    /**
     * Gain, mute, delay, polarity, crossover and PEQ: each is written, verified and read back by path.
     */
    public function testOperations(): void
    {
        $port = new FakePort(FieldState::state());
        $dcx = $this->dcx($port);
        $set = [
            'out1.gain' => -3.5,
            'out1.mute' => false,
            'out2.delay_on' => true,
            'out2.long_delay' => 50,
            'out2.short_delay' => 1000,
            'out2.polarity' => 'Inverted',
            'out1.lowpass_filter' => 'lr24',
            'out1.lowpass_frequency' => 2030,
            'out3.eq_number' => 1,
            'out3.eq1.frequency' => 63,
            'out3.eq1.gain' => 4.5,
            'out3.eq1.q' => 2.0,
        ];
        $changes = [];
        foreach ($set as $path => $value) {
            [$channel, $param] = DcxState::address($path);
            $changes[] = [$channel, $param, DcxState::toRaw($channel, $param, $value)];
        }

        $state = $dcx->write($changes)->toArray();

        self::assertCount(2, $port->sent(Frame::DIRECT), '12 changes in frames of 8');
        self::assertSame(-3.5, $state['outputs'][1]['gain']);
        self::assertFalse($state['outputs'][1]['mute']);
        self::assertEqualsWithDelta(1500 / 343.42, $state['outputs'][2]['delay_ms'], 0.001);
        self::assertSame('Inverted', $state['outputs'][2]['polarity']);
        self::assertSame(['lr24', 2030.0], [$state['outputs'][1]['lowpass_filter'], $state['outputs'][1]['lowpass_frequency']]);
        self::assertSame([63.0, 4.5, 2.0], [$state['outputs'][3]['eqs'][1]['frequency'], $state['outputs'][3]['eqs'][1]['gain'], $state['outputs'][3]['eqs'][1]['q']]);
        self::assertTrue($state['outputs'][2]['mute'], 'untouched values stay');
    }

    public function testWriteThrowsWhenTheReadbackDiffers(): void
    {
        $port = new FakePort(FieldState::state());
        $port->ignored = ['5:3'];

        $this->expectException(DcxException::class);
        $this->expectExceptionMessage('out1.mute wrote false, reads true');

        $this->dcx($port)->write([[5, 3, 0], [5, 2, 100]]);
    }

    public function testWriteRefusesARawValueBeforeSendingAnything(): void
    {
        $port = new FakePort(FieldState::state());

        try {
            $this->dcx($port)->write([[5, 2, 100], [5, 3, 200]]);
            self::fail('expected a refusal');
        } catch (\OutOfRangeException) {
        }

        self::assertSame([], $port->written);
    }

    public function testRestoreReturnsToTheReadBackState(): void
    {
        $port = new FakePort(FieldState::state());
        $dcx = $this->dcx($port);
        $saved = $dcx->read();
        $dcx->write([[5, 2, 100], [6, 73, 1], [6, 75, 0], [7, 69, 3]]);

        $result = $dcx->restore($saved);

        self::assertCount(4, $result['changes']);
        self::assertSame($saved->hash(), $port->state->hash());
        self::assertSame([], $dcx->restore($saved)['changes'], 'a second restore writes nothing');
    }

    private function dcx(FakePort $port): Dcx
    {
        return new Dcx($port, 0, 0.05, 3, 0.0);
    }
}
