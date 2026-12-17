<?php

namespace App\Dcx;

/**
 * One DCX2496 on a serial port: search, ping, state readback, verified writes and restore.
 *
 * A readback sends transmit mode and asks for dump parts 0 and 1, twice, and takes the state only when both reads
 * are byte-equal, as the field session's dcx-readonly.ps1 did. A write sends direct commands of at most
 * Frame::MAX_CHANGES changes. The device does not answer those (DuinoDCX Ultradrive.cpp processOutgoing() lines 83-114
 * waits for none), so every step of a write reads the whole state back and compares it.
 *
 * With a link on, the device also moves values nobody wrote (measured in the hall on 2026-12-17): the crossover link
 * shifts the partner frequency by the ratio of the write, Out2's high-pass 184 to 2510 Hz moved Out1's low-pass from
 * 2510 to 20000 Hz. The stereo link copies a way to the same way of the other systems. So a write switches the links
 * off first, names the linked ways itself (mirrored()) and reaches its target exactly or throws with the outputs muted.
 */
final class Dcx
{
    /** Seconds the line stays quiet before a search stops collecting answers */
    private const SEARCH_QUIET = 0.5;
    /** Most seconds spent draining stale input before a request, against a line that never goes quiet */
    private const DRAIN_LIMIT = 0.5;
    /** Parameter number of "Mute" on every input and output channel (Tables "channel:3") */
    private const MUTE = 3;
    /** Setup parameters that make the device copy or move values: Stereolink, Delay Link, Crossover Link */
    private const LINKS = [6, 8, 9];
    /** Output parameters the stereo link leaves alone: mute, name and source */
    private const UNLINKED = [3, 64, 65];
    /** Output parameters that follow the Delay Link instead: delay on, long and short delay */
    private const DELAYS = [4, 5, 75];
    /** Setup values of "Output Config" lhlhlh and "Stereolink Mode" A+B, the measured combination, with its linked ways */
    private const LHLHLH = 3;
    private const STEREO_A_B = 1;
    private const WAYS = [[5, 7, 9], [6, 8, 10]];

    private string $buffer = '';
    /** @var list<string> frames read but not asked for yet */
    private array $pending = [];
    /** @var array<int, true> ids of other units whose answers arrived since the last request */
    private array $foreignIds = [];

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
            ?? throw new DcxException(\sprintf('DCX2496 %d on %s did not answer a ping within %s s%s.', $this->id, $this->port->describe(), $this->timeout, $this->foreign()));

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
     * Writes the changes as restore() does and returns the state read back.
     *
     * @param list<array{int, int, int}> $changes channel, parameter, raw value
     */
    public function write(array $changes): DcxState
    {
        self::with(DcxState::blank(), $changes);

        $current = $this->read();

        return $this->restore(self::with($current, self::mirrored($current, $changes)))['state'];
    }

    /**
     * The changes plus those the stereo link makes of them on the same way of the other systems, for the state after
     * the changes. Refuses changes that give linked ways different values, since the link would overwrite one.
     *
     * @param list<array{int, int, int}> $changes
     *
     * @return list<array{int, int, int}>
     */
    public static function mirrored(DcxState $state, array $changes): array
    {
        $after = self::with($state, $changes);
        if (1 !== $after->raw(0, 6) || self::STEREO_A_B !== $after->raw(0, 7) || self::LHLHLH !== $after->raw(0, 5)) {
            return $changes;
        }
        $named = [];
        foreach ($changes as [$channel, $param, $raw]) {
            $named[$channel.':'.$param] = $raw;
        }
        foreach ($changes as [$channel, $param, $raw]) {
            if ($channel < 5 || \in_array($param, self::UNLINKED, true) || (\in_array($param, self::DELAYS, true) && 1 !== $after->raw(0, 8))) {
                continue;
            }
            foreach (self::WAYS[($channel - 5) % 2] as $way) {
                $wanted = $named[$way.':'.$param] ?? null;
                if (null === $wanted) {
                    $named[$way.':'.$param] = $raw;
                    if ($raw !== $state->raw($way, $param)) {
                        $changes[] = [$way, $param, $raw];
                    }
                } elseif ($wanted !== $raw) {
                    throw new \InvalidArgumentException(\sprintf('%s and %s are linked and take one value. Give both the same, or set setup.stereolink=off too.', DcxState::path($channel, $param), DcxState::path($way, $param)));
                }
            }
        }

        return $changes;
    }

    /**
     * The links that are on, by path.
     *
     * @return list<string>
     */
    public static function links(DcxState $state): array
    {
        return array_map(
            static fn (int $param): string => DcxState::path(0, $param),
            array_values(array_filter(self::LINKS, static fn (int $param): bool => 1 === $state->raw(0, $param))),
        );
    }

    /**
     * @param list<array{int, int, int}> $changes
     */
    public static function with(DcxState $state, array $changes): DcxState
    {
        foreach ($changes as [$channel, $param, $raw]) {
            $state = $state->with($channel, $param, $raw);
        }

        return $state;
    }

    /**
     * Sends the changes in direct commands and returns the state read back.
     *
     * @param list<array{int, int, int}> $changes
     */
    private function send(array $changes): DcxState
    {
        foreach (array_chunk($changes, Frame::MAX_CHANGES) as $chunk) {
            $this->port->write(Frame::direct($this->id, $chunk));
        }

        return $this->read();
    }

    /**
     * Writes every value that differs from $target in steps: every output that plays is muted and the links go off,
     * then the settings, the target's links, and last the unmutes. After each step the whole state must be the
     * expected one, so nothing plays while a value is wrong or missing; a step that fails leaves the outputs muted.
     * A change of mutes alone needs no pause of the other outputs.
     *
     * With $expected, the device must still hold that state, the one whose difference a person approved; a change on
     * the front panel since then would widen the write, so it throws without writing.
     *
     * @return array{before: DcxState, changes: list<array{int, int, int}>, state: DcxState}
     */
    public function restore(DcxState $target, ?DcxState $expected = null): array
    {
        $current = $this->read();
        if (null !== $expected && $expected->hash() !== $current->hash()) {
            throw new DcxException(\sprintf('The DCX2496 %d on %s changed since its state was shown (%d values differ); nothing written, run it again.', $this->id, $this->port->describe(), \count($expected->diff($current))));
        }
        $changes = $current->diff($target);
        $quiet = $settings = $relink = $unmutes = [];
        foreach ($changes as $change) {
            [$channel, $param, $raw] = $change;
            if ($channel >= 1 && self::MUTE === $param) {
                0 === $raw ? $unmutes[] = $change : $quiet[] = $change;
            } elseif (0 === $channel && \in_array($param, self::LINKS, true)) {
                0 === $raw ? $quiet[] = $change : $relink[] = $change;
            } else {
                $settings[] = $change;
            }
        }
        if ([] !== $settings) {
            foreach (self::LINKS as $param) {
                if (1 === $current->raw(0, $param) && 1 === $target->raw(0, $param)) {
                    $quiet[] = [0, $param, 0];
                    $relink[] = [0, $param, 1];
                }
            }
        }
        if ([] !== $settings || [] !== $relink) {
            foreach (range(5, 10) as $output) {
                if (0 === $current->raw($output, self::MUTE) && 0 === $target->raw($output, self::MUTE)) {
                    $quiet[] = [$output, self::MUTE, 1];
                    $unmutes[] = [$output, self::MUTE, 0];
                }
            }
        }

        $state = $goal = $current;
        $steps = [
            'muting, so outputs may still play' => $quiet,
            'writing the settings; the outputs that played are muted' => $settings,
            'switching the links on; the outputs that played are muted' => $relink,
            'unmuting; every other value is written' => $unmutes,
        ];
        foreach (array_filter($steps) as $name => $step) {
            $goal = self::with($goal, $step);
            try {
                $state = $this->send($step);
            } catch (DcxException $e) {
                throw new DcxException(\sprintf('%s Stopped while %s.', $e->getMessage(), $name), DcxException::WRITE, $e);
            }
            if ([] !== $rest = $goal->diff($state)) {
                throw new DcxException(\sprintf('The DCX2496 did not take every write: %s. Stopped while %s.', self::describe($rest, $goal), $name), DcxException::WRITE);
            }
        }

        return ['before' => $current, 'changes' => $changes, 'state' => $state];
    }

    /**
     * "out4.highpass_frequency is 309, not 2510", at most five of them.
     *
     * @param list<array{int, int, int}> $changes what the device holds
     */
    public static function describe(array $changes, DcxState $wanted): string
    {
        $show = static fn (bool|float|string $value): string => (string) json_encode($value);
        $lines = array_map(
            static fn (array $c): string => \sprintf('%s is %s, not %s', DcxState::path($c[0], $c[1]), $show(DcxState::fromRaw($c[0], $c[1], $c[2])), $show($wanted->value($c[0], $c[1]))),
            \array_slice($changes, 0, 5),
        );

        return implode('; ', $lines).(\count($changes) > 5 ? '; …' : '');
    }

    private function dump(): DcxState
    {
        $this->forget();
        $this->port->write(Frame::transmitMode($this->id));
        $parts = [];
        foreach ([0, 1] as $part) {
            $this->port->write(Frame::dump($this->id, $part));
            $parts[$part] = $this->next(Frame::ANSWER_DUMP, $part, $this->timeout)
                ?? throw new DcxException(\sprintf('no dump part %d within %s s%s', $part, $this->timeout, $this->foreign()));
        }

        return new DcxState($parts[0], $parts[1]);
    }

    /**
     * The next frame with $command (and dump $part), skipping others such as the direct commands the device sends
     * when someone turns a knob in transmit mode. Ping and dump answers must carry this device's id, so a second
     * unit on the line cannot answer for it (search answers carry each answering unit's id). Null when none
     * arrives in $timeout seconds.
     */
    private function next(int $command, ?int $part, float $timeout): ?string
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            while (null !== $frame = array_shift($this->pending)) {
                if ($command !== Frame::command($frame) || (null !== $part && (\strlen($frame) <= Frame::PART_BYTE || $part !== \ord($frame[Frame::PART_BYTE])))) {
                    continue;
                }
                if (Frame::ANSWER_SEARCH !== $command && $this->id !== \ord($frame[Frame::ID_BYTE])) {
                    $this->foreignIds[\ord($frame[Frame::ID_BYTE])] = true;
                    continue;
                }

                return $frame;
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
     * Drops what arrived before a new request, also what still waits in the port, so a late answer to an earlier
     * one is not taken for the next.
     */
    private function forget(): void
    {
        $deadline = microtime(true) + self::DRAIN_LIMIT;
        while ('' !== $this->port->read(0.0) && microtime(true) < $deadline) {
        }
        $this->buffer = '';
        $this->pending = [];
        $this->foreignIds = [];
    }

    /**
     * ", answers came from device id 3" when answers of other units arrived instead, for the error message.
     */
    private function foreign(): string
    {
        return [] === $this->foreignIds ? '' : \sprintf(', answers came from device id %s', implode(', ', array_keys($this->foreignIds)));
    }
}
