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

    public function testPingRefusesTheAnswerOfAnotherUnit(): void
    {
        $port = new FakePort(FieldState::neutral());
        $port->answerAs = 3;

        $this->expectException(DcxException::class);
        $this->expectExceptionMessage('answers came from device id 3');

        (new Dcx($port, 0, 0.05))->ping();
    }

    public function testReadRefusesDumpsOfAnotherUnit(): void
    {
        $port = new FakePort(FieldState::state());
        $port->answerAs = 2;

        $this->expectException(DcxException::class);
        $this->expectExceptionMessage('answers came from device id 2');

        (new Dcx($port, 0, 0.05, 2, 0.0))->read();
    }

    public function testAStaleAnswerOnTheLineIsDrainedBeforeTheRequest(): void
    {
        $port = new FakePort(FieldState::neutral());
        $port->queue(FakePort::pingAnswer(0, 0x07));

        $levels = $this->dcx($port)->ping();

        self::assertSame(-40, $levels['outputs'][1]['level'], 'the fresh answer, not the stale 0 dB one');
    }

    public function testReadTakesAnswersInFragments(): void
    {
        $port = new FakePort(FieldState::state());
        $port->chunk = 7;
        $port->noise = "\x00";

        self::assertSame(FieldState::state()->hash(), $this->dcx($port)->read()->hash());
    }

    public function testAnUnmuteWaitsUntilTheOtherChangesReadBackRight(): void
    {
        $port = new FakePort(FieldState::state());
        $dcx = $this->dcx($port);

        $dcx->write([[5, 3, 0], [5, 2, 100], [6, 3, 1]]);

        $direct = $port->sent(Frame::DIRECT);
        self::assertCount(2, $direct);
        self::assertSame("\x02\x06\x03\x00\x01\x05\x02\x00\x64", substr($direct[0], 7, 9), 'the mute first, then the gain');
        self::assertSame("\x01\x05\x03\x00\x00", substr($direct[1], 7, 5), 'the unmute alone, last');
    }

    public function testNoUnmuteWhenAnotherChangeFailed(): void
    {
        $port = new FakePort(FieldState::state());
        $port->ignored = ['5:2'];

        try {
            $this->dcx($port)->write([[5, 3, 0], [5, 2, 100]]);
            self::fail('The ignored gain must throw.');
        } catch (DcxException) {
        }

        self::assertCount(1, $port->sent(Frame::DIRECT));
        self::assertTrue($port->state->value(5, 3), 'Out1 stays muted');
    }

    public function testRestoreRefusesADeviceThatChangedSinceItWasShown(): void
    {
        $port = new FakePort(FieldState::state());
        $shown = FieldState::state()->with(5, 2, 100);

        try {
            $this->dcx($port)->restore(FieldState::neutral(), $shown);
            self::fail('A changed device must throw.');
        } catch (DcxException $e) {
            self::assertStringContainsString('changed since its state was shown', $e->getMessage());
        }
        self::assertSame([], $port->sent(Frame::DIRECT));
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

        self::assertCount(3, $port->sent(Frame::DIRECT), '11 changes in frames of 8, then the unmute alone');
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
