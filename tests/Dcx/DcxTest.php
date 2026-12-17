<?php

namespace App\Tests\Dcx;

use App\Command\DcxCommand;
use App\Dcx\Dcx;
use App\Dcx\DcxException;
use App\Dcx\DcxState;
use App\Dcx\Frame;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Connection, readback, the single operations and restore against the simulated device.
 */
final class DcxTest extends TestCase
{
    /** The hall's DCX with the stereo link A+B and the crossover link on, Out1 to Out4 playing */
    private const LINKS_ON = __DIR__.'/../../files/presets/2026-12-17-links.dcx.json';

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

        $port->state = $port->state->with(6, 3, 0);
        $dcx->write([[5, 3, 0], [5, 2, 100], [6, 3, 1]]);

        $direct = $port->sent(Frame::DIRECT);
        self::assertCount(3, $direct);
        self::assertSame("\x01\x06\x03\x00\x01", substr($direct[0], 7, 5), 'the mute first');
        self::assertSame("\x01\x05\x02\x00\x64", substr($direct[1], 7, 5), 'then the gain');
        self::assertSame("\x01\x05\x03\x00\x00", substr($direct[2], 7, 5), 'the unmute alone, last');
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
        $this->expectExceptionMessage('out1.mute is true, not false. Stopped while unmuting');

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

    /**
     * The case of 2026-12-17 in the hall: with the links on, a write of Out2's high-pass alone also moved Out1's
     * low-pass. Now only the linked high ways follow, and the playing outputs are muted meanwhile.
     */
    public function testAWriteWithBothLinksOnMovesNothingElse(): void
    {
        $before = DcxCommand::load(self::LINKS_ON);
        $port = new FakePort($before);

        $after = $this->dcx($port)->write([[6, 67, DcxState::toRaw(6, 67, 2000)]]);

        self::assertSame(['out2.highpass_frequency', 'out4.highpass_frequency', 'out6.highpass_frequency'], array_map(static fn (array $c): string => DcxState::path($c[0], $c[1]), $before->diff($after)));
        self::assertSame(['setup.stereolink', 'setup.crossover_link'], Dcx::links($after));
        $direct = $port->sent(Frame::DIRECT);
        self::assertCount(4, $direct);
        foreach ([5, 6, 7, 8] as $output) {
            self::assertStringContainsString(\chr($output)."\x03\x00\x01", $direct[0], 'muted in the first step');
            self::assertStringContainsString(\chr($output)."\x03\x00\x00", $direct[3], 'unmuted in the last');
        }
        self::assertStringContainsString("\x00\x06\x00\x00\x00\x09\x00\x00", $direct[0], 'both links off');
    }

    public function testLinkedWaysTakeOneValue(): void
    {
        $port = new FakePort(DcxCommand::load(self::LINKS_ON));
        $gain = [[5, 2, 100], [7, 2, 90]];
        try {
            $this->dcx($port)->write($gain);
            self::fail('The link would overwrite one of them.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('out1.gain and out3.gain are linked', $e->getMessage());
        }
        self::assertSame([], $port->sent(Frame::DIRECT));

        $state = $this->dcx($port)->write([[0, 6, 0], ...$gain]);
        self::assertSame([100, 90], [$state->raw(5, 2), $state->raw(7, 2)], 'with the link switched off too');
    }

    public function testAMuteAloneLeavesTheOtherOutputsPlaying(): void
    {
        $port = new FakePort(DcxCommand::load(self::LINKS_ON));

        $this->dcx($port)->write([[5, 3, 1]]);

        self::assertCount(1, $port->sent(Frame::DIRECT));
        self::assertSame([1, 0], [$port->state->raw(5, 3), $port->state->raw(6, 3)]);
    }

    /**
     * The cable drops after the mutes, then after the settings: either way nothing plays, and the message says so.
     */
    #[TestWith([1, 'Stopped while writing the settings; the outputs that played are muted.'])]
    #[TestWith([2, 'Stopped while switching the links on; the outputs that played are muted.'])]
    #[TestWith([3, 'Stopped while unmuting; every other value is written.'])]
    public function testACableDropLeavesTheOutputsMuted(int $commands, string $message): void
    {
        $port = new FakePort(DcxCommand::load(self::LINKS_ON));
        $port->cut = $commands;

        try {
            $this->dcx($port)->write([[6, 67, DcxState::toRaw(6, 67, 2000)]]);
            self::fail('The lost line must throw.');
        } catch (DcxException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertSame(DcxException::WRITE, $e->getCode());
        }
        self::assertSame([1, 1, 1, 1, 1, 1], array_map(static fn (int $output): int => $port->state->raw($output, 3), range(5, 10)));
    }

    /**
     * From and to the states of the hall rig, one with both links on and one with them off. The values count, not the
     * hash: the real dumps end in a checksum byte per part that the fake does not recompute.
     */
    public function testTheVersionedStatesRestoreExactly(): void
    {
        $off = DcxCommand::load(__DIR__.'/../../files/presets/2026-12-17-optimal-order.dcx.json');
        $on = DcxCommand::load(self::LINKS_ON);
        self::assertSame([], Dcx::links($off));
        self::assertSame(['setup.stereolink', 'setup.crossover_link'], Dcx::links($on));
        $port = new FakePort($off);
        $dcx = $this->dcx($port);

        foreach ([$on, $off, $on] as $target) {
            $dcx->restore($target);
            self::assertSame([], $port->state->diff($target));
        }
        // A crossover moved at the front panel with the links on, then back
        $port->write(Frame::direct(0, [[8, 67, DcxState::toRaw(8, 67, 309)]]));
        self::assertNotSame($on->raw(7, 69), $port->state->raw(7, 69), 'the link moved the partner');
        self::assertNotSame([], $port->state->diff($on));
        $dcx->restore($on);
        self::assertSame([], $port->state->diff($on));
    }

    /**
     * A link that copies wrong values when it comes back stops the restore before anything unmutes.
     */
    public function testNothingUnmutesWhenALinkMovesAValue(): void
    {
        $target = DcxCommand::load(self::LINKS_ON)->with(9, 69, 0);
        $port = new FakePort(DcxCommand::load(self::LINKS_ON)->with(5, 2, 100));

        try {
            $this->dcx($port)->restore($target);
            self::fail('The copied low-pass must throw.');
        } catch (DcxException $e) {
            self::assertStringContainsString('out5.lowpass_frequency is 2510, not 20. Stopped while switching the links on', $e->getMessage());
        }
        self::assertSame(1, $port->state->raw(5, 3), 'Out1 stays muted');
    }

    private function dcx(FakePort $port): Dcx
    {
        return new Dcx($port, 0, 0.05, 3, 0.0);
    }
}
