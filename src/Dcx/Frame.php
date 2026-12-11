<?php

namespace App\Dcx;

/**
 * SysEx frames of the DCX2496: F0 00 20 32 <device id> 0E <command> … F7.
 *
 * Commands and answer lengths after DuinoDCX DuinoDCX/Ultradrive.h lines 24-45 and Ultradrive.cpp lines 152-170
 * (search, transmit mode, ping, dump) and dcx-ui src/dcx2496/parser.js serializeCommands() (direct command).
 */
final class Frame
{
    public const HEADER = "\xF0\x00\x20\x32";
    public const END = "\xF7";

    /** Device id a search goes to, every device answers it */
    public const SEARCH_ID = 0x20;

    public const SEARCH = 0x40;
    public const PING = 0x44;
    public const TRANSMIT_MODE = 0x3F;
    public const DUMP = 0x50;
    public const DIRECT = 0x20;

    public const ANSWER_SEARCH = 0x00;
    public const ANSWER_PING = 0x04;
    public const ANSWER_DUMP = 0x10;

    public const SEARCH_LENGTH = 26;
    public const PING_LENGTH = 25;
    /** Lengths of dump parts 0 and 1, the field session read the same */
    public const PART_LENGTHS = [1015, 911];

    /** Byte offsets in a frame */
    public const ID_BYTE = 4;
    public const COMMAND_BYTE = 6;
    public const PART_BYTE = 12;

    /** Longest frame taken; a dump part is the longest answer (1015 bytes), anything longer is line noise */
    public const MAX_LENGTH = 2048;

    /** Most parameter changes in one direct command; neither source names a limit, 8 stays far below a dump's size */
    public const MAX_CHANGES = 8;

    public static function search(): string
    {
        return self::build(self::SEARCH_ID, self::SEARCH, '');
    }

    public static function ping(int $id): string
    {
        return self::build($id, self::PING, "\x00\x00");
    }

    /**
     * Sent before a dump request, as DuinoDCX does before every resync.
     */
    public static function transmitMode(int $id): string
    {
        return self::build($id, self::TRANSMIT_MODE, "\x0C\x00");
    }

    public static function dump(int $id, int $part): string
    {
        if (0 !== $part && 1 !== $part) {
            throw new \InvalidArgumentException(\sprintf('A dump has parts 0 and 1, got %d.', $part));
        }

        return self::build($id, self::DUMP, "\x01\x00".\chr($part));
    }

    /**
     * Sets parameters: each change is channel (0 setup, 1..4 inputs, 5..10 outputs), parameter number and raw value
     * 0..16383, sent as value / 128 and value % 128.
     *
     * @param list<array{int, int, int}> $changes
     */
    public static function direct(int $id, array $changes): string
    {
        if ([] === $changes || \count($changes) > self::MAX_CHANGES) {
            throw new \InvalidArgumentException(\sprintf('A direct command takes 1..%d changes, got %d.', self::MAX_CHANGES, \count($changes)));
        }
        $body = \chr(\count($changes));
        foreach ($changes as [$channel, $param, $raw]) {
            if ($channel < 0 || $channel > 10 || $param < 0 || $param > 127 || $raw < 0 || $raw > 16383) {
                throw new \InvalidArgumentException(\sprintf('Change out of range: channel %d, parameter %d, value %d.', $channel, $param, $raw));
            }
            $body .= \chr($channel).\chr($param).\chr($raw >> 7).\chr($raw & 0x7F);
        }

        return self::build($id, self::DIRECT, $body);
    }

    /**
     * Cuts the complete frames off the front of $buffer and returns them. Bytes before an F0 are dropped, an
     * incomplete frame stays in $buffer. SysEx data bytes stay below 0x80, so an F0 inside a frame means its F7 got
     * lost: the cut frame is dropped and the next one starts at that F0. An unfinished frame longer than
     * MAX_LENGTH is dropped as well, so noise without F7 cannot grow the buffer.
     *
     * @return list<string>
     */
    public static function split(string &$buffer): array
    {
        $frames = [];
        while (true) {
            $start = strpos($buffer, "\xF0");
            if (false === $start) {
                $buffer = '';

                return $frames;
            }
            $end = strpos($buffer, self::END, $start);
            $next = strpos($buffer, "\xF0", $start + 1);
            if (false !== $next && (false === $end || $next < $end)) {
                $buffer = (string) substr($buffer, $next);
                continue;
            }
            if (false === $end) {
                $buffer = \strlen($buffer) - $start > self::MAX_LENGTH ? '' : substr($buffer, $start);

                return $frames;
            }
            if ($end - $start + 1 <= self::MAX_LENGTH) {
                $frames[] = substr($buffer, $start, $end - $start + 1);
            }
            $buffer = (string) substr($buffer, $end + 1);
        }
    }

    /**
     * The command byte of a frame of the DCX2496, null for anything else.
     */
    public static function command(string $frame): ?int
    {
        if (\strlen($frame) <= self::COMMAND_BYTE || !str_starts_with($frame, self::HEADER) || "\x0E" !== $frame[5]) {
            return null;
        }

        return \ord($frame[self::COMMAND_BYTE]);
    }

    /**
     * Search answer: device id, firmware version and the name set on the device (dcx-ui parser.js parseDevices()).
     *
     * @return array{id: int, version: string, name: string}
     */
    public static function parseSearch(string $frame): array
    {
        if (self::SEARCH_LENGTH !== \strlen($frame) || self::ANSWER_SEARCH !== self::command($frame)) {
            throw new DcxException(\sprintf('Not a search answer: %s', bin2hex($frame)));
        }

        return [
            'id' => \ord($frame[self::ID_BYTE]),
            'version' => \ord($frame[7]).'.'.\ord($frame[8]),
            'name' => trim(substr($frame, 9, 16)),
        ];
    }

    /**
     * Ping answer: input and output level LEDs and limiter flags (dcx-ui parser.js parseStatus()). Level is the
     * lowest lit LED in dB, null when none is lit.
     *
     * @return array{inputs: array<string, array{level: ?int, limited: bool}>, outputs: array<int, array{level: ?int, limited: bool}>}
     */
    public static function parsePing(string $frame): array
    {
        if (self::PING_LENGTH !== \strlen($frame) || self::ANSWER_PING !== self::command($frame)) {
            throw new DcxException(\sprintf('Not a ping answer: %s', bin2hex($frame)));
        }
        $levels = [null, -40, -30, -20, -10, -5, -2, 0];
        $meter = static function (int $byte) use ($levels): array {
            return ['level' => $levels[$byte & ~0x20] ?? null, 'limited' => 0 !== ($byte & 0x20)];
        };
        $inputs = $outputs = [];
        foreach (['A', 'B', 'C'] as $k => $name) {
            $inputs[$name] = $meter(\ord($frame[8 + $k]));
        }
        foreach (range(1, 6) as $k => $output) {
            $outputs[$output] = $meter(\ord($frame[11 + $k]));
        }

        return ['inputs' => $inputs, 'outputs' => $outputs];
    }

    private static function build(int $id, int $command, string $body): string
    {
        if ($id < 0 || $id > 0x7F) {
            throw new \InvalidArgumentException(\sprintf('Device id must be 0..127, got %d.', $id));
        }

        return self::HEADER.\chr($id)."\x0E".\chr($command).$body.self::END;
    }
}
