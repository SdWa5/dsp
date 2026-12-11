<?php

namespace App\Tests\Dcx;

use App\Dcx\DcxState;
use App\Dcx\Frame;
use App\Dcx\SerialPort;

/**
 * A simulated DCX2496 behind a serial port. It answers search, ping and dump requests from its state and patches
 * its state on direct commands, as the DuinoDCX sources describe the device. Faults can be planted: dropped or
 * flickering dumps, ignored parameters, line noise, answers in fragments, answers that carry another unit's id and
 * stale bytes still queued on the line.
 */
final class FakePort implements SerialPort
{
    /** @var list<string> every frame written, in order */
    public array $written = [];
    /** Dump answers left to drop */
    public int $dropDumps = 0;
    /** Dump answers left that come with one flipped value */
    public int $flickerDumps = 0;
    /** @var list<string> parameters ("channel:param") the device ignores on a direct command */
    public array $ignored = [];
    /** Bytes sent before every answer, as line noise */
    public string $noise = '';
    /** Most bytes one read returns, 0 for all; a USB adapter hands a frame over in pieces */
    public int $chunk = 0;
    /** Device id the answers carry, null for the own id; a second unit answering for this one */
    public ?int $answerAs = null;

    private string $out = '';

    public function __construct(public DcxState $state, public string $name = 'SdWa5 DCX', public int $id = 0)
    {
    }

    public function write(string $bytes): void
    {
        $buffer = $bytes;
        foreach (Frame::split($buffer) as $frame) {
            $this->written[] = $frame;
            $this->answer($frame);
        }
    }

    public function read(float $timeout): string
    {
        $size = $this->chunk > 0 ? $this->chunk : \strlen($this->out);
        $out = substr($this->out, 0, $size);
        $this->out = (string) substr($this->out, $size);

        return $out;
    }

    /**
     * Puts bytes on the line as if they arrived before the next request, such as a late answer.
     */
    public function queue(string $bytes): void
    {
        $this->out .= $bytes;
    }

    /**
     * A ping answer: inputs A -10 dB, B none, C 0 dB limited; outputs 1..6 at the given LED byte; 25 bytes.
     */
    public static function pingAnswer(int $id, int $outputs = 0x01): string
    {
        return Frame::HEADER.\chr($id)."\x0E\x04\x00\x04\x00\x27".str_repeat(\chr($outputs), 6).str_repeat("\x00", 7).Frame::END;
    }

    public function close(): void
    {
    }

    public function describe(): string
    {
        return 'fake';
    }

    /**
     * The written frames with the given command byte.
     *
     * @return list<string>
     */
    public function sent(int $command): array
    {
        return array_values(array_filter($this->written, static fn (string $f): bool => $command === Frame::command($f)));
    }

    private function answer(string $frame): void
    {
        $command = Frame::command($frame);
        $id = \ord($frame[Frame::ID_BYTE]);
        if (Frame::SEARCH === $command && Frame::SEARCH_ID === $id) {
            $this->out .= $this->noise.Frame::HEADER.\chr($this->id)."\x0E\x00\x01\x15".str_pad($this->name, 16).Frame::END;

            return;
        }
        if ($id !== $this->id) {
            return;
        }
        if (Frame::PING === $command) {
            $this->out .= $this->noise.self::pingAnswer($this->answerAs ?? $this->id);

            return;
        }
        if (Frame::DUMP === $command) {
            if ($this->dropDumps > 0) {
                --$this->dropDumps;

                return;
            }
            $state = $this->state;
            if ($this->flickerDumps > 0) {
                --$this->flickerDumps;
                $state = $state->with(5, 2, ($state->raw(5, 2) + 1) % 300);
            }
            $part = $state->part(\ord($frame[9]));
            if (null !== $this->answerAs) {
                $part[Frame::ID_BYTE] = \chr($this->answerAs);
            }
            $this->out .= $this->noise.$part;

            return;
        }
        if (Frame::DIRECT === $command) {
            $count = \ord($frame[7]);
            for ($i = 0; $i < $count; ++$i) {
                [$channel, $param, $hi, $lo] = array_map(\ord(...), str_split(substr($frame, 8 + 4 * $i, 4)));
                if (!\in_array($channel.':'.$param, $this->ignored, true)) {
                    $this->state = $this->state->with($channel, $param, $hi * 128 + $lo);
                }
            }
        }
    }
}
