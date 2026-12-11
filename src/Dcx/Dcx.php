<?php

namespace App\Dcx;

/**
 * One DCX2496 on a serial port: search, ping, state readback, verified writes and restore.
 *
 * A readback sends transmit mode and asks for dump parts 0 and 1, twice, and takes the state only when both reads
 * are byte-equal, as the field session's dcx-readonly.ps1 did. A write sends direct commands of at most
 * Frame::MAX_CHANGES changes, reads back and throws when any written value differs. The device does not answer a
 * direct command (DuinoDCX Ultradrive.cpp processOutgoing() lines 83-114 waits for none).
 */
final class Dcx
{
    /** Seconds the line stays quiet before a search stops collecting answers */
    private const SEARCH_QUIET = 0.5;

    private string $buffer = '';
    /** @var list<string> frames read but not asked for yet */
    private array $pending = [];

    /**
     * @param int   $id       device id set on the DCX2496 (0 in the field session)
     * @param float $timeout  seconds to wait for one answer frame; a dump part takes ca. 0.3 s at 38400 baud
     * @param int   $attempts readbacks before giving up on unequal or missing dumps
     * @param float $pause    seconds between attempts
     */
    public function __construct(
        private readonly SerialPort $port,
        private readonly int $id = 0,
        private readonly float $timeout = 2.0,
        private readonly int $attempts = 3,
        private readonly float $pause = 0.3,
    ) {
    }

    public function id(): int
    {
        return $this->id;
    }

    public function port(): SerialPort
    {
        return $this->port;
    }

    /**
     * Every device on the line that answers a search.
     *
     * @return list<array{id: int, version: string, name: string}>
     */
    public function search(): array
    {
        $this->forget();
        $this->port->write(Frame::search());
        $devices = [];
        $deadline = microtime(true) + $this->timeout;
        while (microtime(true) < $deadline) {
            $frame = $this->next(Frame::ANSWER_SEARCH, null, min(self::SEARCH_QUIET, $deadline - microtime(true)));
            if (null === $frame) {
                if ([] !== $devices) {
                    break;
                }
                continue;
            }
            $device = Frame::parseSearch($frame);
            $devices[$device['id']] = $device;
        }
        ksort($devices);

        return array_values($devices);
    }

    /**
     * Level LEDs and limiter flags, proof that the device with this id answers.
     *
     * @return array{inputs: array<string, array{level: ?int, limited: bool}>, outputs: array<int, array{level: ?int, limited: bool}>}
     */
    public function ping(): array
    {
        $this->forget();
        $this->port->write(Frame::ping($this->id));
        $frame = $this->next(Frame::ANSWER_PING, null, $this->timeout)
            ?? throw new DcxException(\sprintf('DCX2496 %d on %s did not answer a ping within %s s.', $this->id, $this->port->describe(), $this->timeout));

        return Frame::parsePing($frame);
    }

    public function read(): DcxState
    {
        $last = null;
        $problem = 'no answer';
        for ($attempt = 1; $attempt <= $this->attempts; ++$attempt) {
            if ($attempt > 1) {
                usleep((int) ($this->pause * 1e6));
            }
            try {
                $state = $this->dump();
            } catch (DcxException $e) {
                $problem = $e->getMessage();
                $last = null;
                continue;
            }
            if (null !== $last && $last->hash() === $state->hash()) {
                return $state;
            }
            $problem = null === $last ? 'only one read' : 'two reads differed';
            $last = $state;
        }

        throw new DcxException(\sprintf('No stable readback from DCX2496 %d on %s after %d attempts: %s.', $this->id, $this->port->describe(), $this->attempts, $problem));
    }

    /**
     * Writes the changes and returns the state read back. Throws when a written value reads back differently; the
     * device then holds whatever it took, which the message lists.
     *
     * @param list<array{int, int, int}> $changes channel, parameter, raw value
     */
    public function write(array $changes): DcxState
    {
        $check = DcxState::blank();
        foreach ($changes as [$channel, $param, $raw]) {
            $check->with($channel, $param, $raw);
        }
        foreach (array_chunk($changes, Frame::MAX_CHANGES) as $chunk) {
            $this->port->write(Frame::direct($this->id, $chunk));
        }
        $state = $this->read();
        $wrong = [];
        foreach ($changes as [$channel, $param, $raw]) {
            $got = $state->raw($channel, $param);
            if ($got !== $raw) {
                $wrong[] = \sprintf('%s wrote %s, reads %s', DcxState::path($channel, $param), json_encode(DcxState::fromRaw($channel, $param, $raw)), json_encode(DcxState::fromRaw($channel, $param, $got)));
            }
        }
        if ([] !== $wrong) {
            throw new DcxException('The DCX2496 did not take every write: '.implode('; ', $wrong).'.', DcxException::MISMATCH);
        }

        return $state;
    }

    /**
     * Writes every value that differs from $target and returns the changes and the state read back.
     *
     * @return array{changes: list<array{int, int, int}>, state: DcxState}
     */
    public function restore(DcxState $target): array
    {
        $current = $this->read();
        $changes = $current->diff($target);
        if ([] === $changes) {
            return ['changes' => [], 'state' => $current];
        }
        $state = $this->write($changes);
        if ([] !== $rest = $state->diff($target)) {
            throw new DcxException(\sprintf('After the restore %d values still differ, first %s.', \count($rest), DcxState::path($rest[0][0], $rest[0][1])), DcxException::MISMATCH);
        }

        return ['changes' => $changes, 'state' => $state];
    }

    private function dump(): DcxState
    {
        $this->forget();
        $this->port->write(Frame::transmitMode($this->id));
        $parts = [];
        foreach ([0, 1] as $part) {
            $this->port->write(Frame::dump($this->id, $part));
            $parts[$part] = $this->next(Frame::ANSWER_DUMP, $part, $this->timeout)
                ?? throw new DcxException(\sprintf('no dump part %d within %s s', $part, $this->timeout));
        }

        return new DcxState($parts[0], $parts[1]);
    }

    /**
     * The next frame with $command (and dump $part), skipping others such as the direct commands the device sends
     * when someone turns a knob in transmit mode. Null when none arrives in $timeout seconds.
     */
    private function next(int $command, ?int $part, float $timeout): ?string
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            while (null !== $frame = array_shift($this->pending)) {
                if ($command === Frame::command($frame) && (null === $part || \strlen($frame) > Frame::PART_BYTE && $part === \ord($frame[Frame::PART_BYTE]))) {
                    return $frame;
                }
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return null;
            }
            $this->buffer .= $this->port->read($left);
            $this->pending = Frame::split($this->buffer);
        }
    }

    /**
     * Drops what arrived before a new request, so a late answer to an earlier one is not taken for the next.
     */
    private function forget(): void
    {
        $this->buffer = '';
        $this->pending = [];
    }
}
