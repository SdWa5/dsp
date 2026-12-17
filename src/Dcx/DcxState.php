<?php

namespace App\Dcx;

/**
 * The whole state of a DCX2496 as its two dump parts, the frames the device sends after Frame::dump().
 *
 * A dump's data bytes are 7-bit; a value sits at a low byte, an optional carrier bit that is its bit 7 and an
 * optional high byte that holds bits 8 on (Tables::LOCATIONS, DuinoDCX Ultradrive.cpp patchBuffer() lines
 * 275-306). Value = low + 128 · carrier bit + 256 · high. Channel 0 is the setup, 1..4 the inputs A, B, C and Sum,
 * 5..10 the outputs 1..6. A path names a parameter for people: "setup.air_temperature", "inA.gain",
 * "out2.mute", "out2.eq3.frequency".
 */
final class DcxState
{
    public const INPUTS = ['A', 'B', 'C', 'Sum'];
    public const OUTPUTS = 6;
    public const EQS = 9;

    /** Speed of sound in m/s at $celsius, as dcx-ui src/Delay.js line 40 */
    public static function speedOfSound(float $celsius): float
    {
        return 331.3 + 0.606 * $celsius;
    }

    /**
     * @param string $part0 the dump frame of part 0, F0 … F7
     * @param string $part1 the dump frame of part 1
     */
    public function __construct(private string $part0, private string $part1)
    {
        foreach ([$part0, $part1] as $part => $frame) {
            if (Frame::PART_LENGTHS[$part] !== \strlen($frame) || Frame::ANSWER_DUMP !== Frame::command($frame)
                || $part !== \ord($frame[Frame::PART_BYTE]) || !str_ends_with($frame, Frame::END)) {
                throw new DcxException(\sprintf('Dump part %d is broken (%d bytes, expected %d).', $part, \strlen($frame), Frame::PART_LENGTHS[$part]));
            }
        }
    }

    /**
     * An all-zero state with valid frames, the start for test fixtures. Its bytes 7..11 are unknown on a real
     * device and stay zero.
     */
    public static function blank(int $id = 0): self
    {
        $parts = [];
        foreach (Frame::PART_LENGTHS as $part => $length) {
            $frame = str_repeat("\x00", $length);
            $frame = substr_replace($frame, Frame::HEADER.\chr($id)."\x0E".\chr(Frame::ANSWER_DUMP), 0, 7);
            $frame[Frame::PART_BYTE] = \chr($part);
            $frame[$length - 1] = Frame::END;
            $parts[] = $frame;
        }

        return new self($parts[0], $parts[1]);
    }

    public function part(int $part): string
    {
        return 0 === $part ? $this->part0 : $this->part1;
    }

    public function hash(): string
    {
        return hash('sha256', $this->part0.$this->part1);
    }

    public function raw(int $channel, int $param): int
    {
        [$lowPart, $lowByte, $msbPart, $msbByte, $msbBit, $highPart, $highByte] = self::location($channel, $param);
        $value = \ord($this->part($lowPart)[$lowByte]);
        if ($msbByte >= 0 && 0 !== (\ord($this->part($msbPart)[$msbByte]) & (1 << $msbBit))) {
            $value += 128;
        }
        if ($highByte >= 0) {
            $value += 256 * \ord($this->part($highPart)[$highByte]);
        }

        return $value;
    }

    /**
     * A copy with one raw value replaced, the way DuinoDCX patches its copy after a direct command.
     */
    public function with(int $channel, int $param, int $raw): self
    {
        [$lowPart, $lowByte, $msbPart, $msbByte, $msbBit, $highPart, $highByte] = self::location($channel, $param);
        $limit = $highByte >= 0 ? 32767 : ($msbByte >= 0 ? 255 : 127);
        if ($raw < 0 || $raw > $limit) {
            throw new \OutOfRangeException(\sprintf('%s takes raw 0..%d, got %d.', self::path($channel, $param), $limit, $raw));
        }
        $parts = [$this->part0, $this->part1];
        $parts[$lowPart] = substr_replace($parts[$lowPart], \chr($raw & 0x7F), $lowByte, 1);
        if ($msbByte >= 0) {
            $carrier = \ord($parts[$msbPart][$msbByte]);
            $carrier = 0 !== ($raw & 0x80) ? $carrier | (1 << $msbBit) : $carrier & ~(1 << $msbBit);
            $parts[$msbPart] = substr_replace($parts[$msbPart], \chr($carrier), $msbByte, 1);
        }
        if ($highByte >= 0) {
            $parts[$highPart] = substr_replace($parts[$highPart], \chr($raw >> 8), $highByte, 1);
        }

        return new self($parts[0], $parts[1]);
    }

    /**
     * The value in the unit of its definition: dB, cm, mm, °C, a bool, a frequency in Hz or Q as float, or the
     * label of an enum.
     */
    public function value(int $channel, int $param): bool|float|string
    {
        return self::fromRaw($channel, $param, $this->raw($channel, $param));
    }

    public static function fromRaw(int $channel, int $param, int $raw): bool|float|string
    {
        $definition = self::definition($channel, $param);

        return match ($definition['type']) {
            'bool' => 0 !== $raw,
            'number' => round($definition['min'] + $definition['step'] * $raw, 4),
            default => self::label($definition, $raw),
        };
    }

    /**
     * The raw value of $value in the unit of its definition. Numbers round to their step, a numeric enum (frequency,
     * Q) takes its nearest entry, a frequency at most 1/6 octave away, any other enum its label.
     */
    public static function toRaw(int $channel, int $param, bool|int|float|string $value): int
    {
        $definition = self::definition($channel, $param);
        $path = self::path($channel, $param);
        if ('bool' === $definition['type']) {
            return match (true) {
                \is_bool($value) => (int) $value,
                \in_array($value, [0, 1, '0', '1'], true) => (int) $value,
                \in_array($value, ['on', 'true', 'yes'], true) => 1,
                \in_array($value, ['off', 'false', 'no'], true) => 0,
                default => throw new \InvalidArgumentException(\sprintf('%s takes on or off, got "%s".', $path, $value)),
            };
        }
        if ('number' === $definition['type']) {
            if (!is_numeric($value)) {
                throw new \InvalidArgumentException(\sprintf('%s takes a number, got "%s".', $path, $value));
            }
            $value = (float) $value;
            if ($value < $definition['min'] - 1e-9 || $value > $definition['max'] + 1e-9) {
                throw new \OutOfRangeException(\sprintf('%s takes %s..%s, got %s.', $path, $definition['min'], $definition['max'], $value));
            }

            return (int) round(($value - $definition['min']) / $definition['step']);
        }
        $list = Tables::LISTS[(string) $definition['values']];
        if (self::isNumericList($definition) && is_numeric($value)) {
            if ((float) $value <= 0) {
                throw new \OutOfRangeException(\sprintf('%s takes a value above 0, got %s.', $path, $value));
            }
            $best = 0;
            foreach ($list as $k => $entry) {
                if (abs(log((float) $entry / (float) $value)) < abs(log((float) $list[$best] / (float) $value))) {
                    $best = $k;
                }
            }
            // A slip such as 2.5 for 2.5 kHz must not send bass to a horn driver
            if ('LOG_FREQUENCY_SCALE' === $definition['values'] && abs(log((float) $value / (float) $list[$best], 2)) > 1 / 6 + 1e-9) {
                throw new \OutOfRangeException(\sprintf('%s takes %s..%s Hz, got %s.', $path, $list[0], $list[array_key_last($list)], $value));
            }

            return $best;
        }
        foreach ($list as $k => $entry) {
            if (0 === strcasecmp($entry, (string) $value)) {
                return $k;
            }
        }

        throw new \InvalidArgumentException(\sprintf('%s takes one of %s, got "%s".', $path, implode(', ', $list), $value));
    }

    /**
     * Total delay of a channel in ms: long delay (cm) plus, on outputs, short delay (mm), 0 when its delay is off.
     * With delay correction on the speed of sound follows the set air temperature, else 20 °C (dcx-ui src/Delay.js
     * lines 38-41).
     */
    public function delayMs(int $channel): float
    {
        if (true !== $this->value($channel, 4)) {
            return 0.0;
        }
        $mm = 10 * (float) $this->value($channel, 5) + ($channel >= 5 ? (float) $this->value($channel, 75) : 0.0);
        $celsius = true === $this->value(0, 10) ? (float) $this->value(0, 11) : 20.0;

        return $mm / self::speedOfSound($celsius);
    }

    /**
     * Every parameter whose raw value differs in $target, as changes that turn this state into $target, setup first
     * and then channel by channel in parameter order.
     *
     * @return list<array{int, int, int}>
     */
    public function diff(self $target): array
    {
        $changes = [];
        foreach (self::addresses() as [$channel, $param]) {
            $raw = $target->raw($channel, $param);
            if ($raw !== $this->raw($channel, $param)) {
                $changes[] = [$channel, $param, $raw];
            }
        }

        return $changes;
    }

    /**
     * Every value by path group, in the units of value(), with the total delay of each channel added.
     *
     * @return array{setup: array<string, mixed>, inputs: array<string, array<string, mixed>>, outputs: array<int, array<string, mixed>>}
     */
    public function toArray(): array
    {
        $setup = [];
        $channels = array_fill(1, 10, []);
        foreach (self::addresses() as [$channel, $param]) {
            $value = $this->value($channel, $param);
            $name = self::name($channel, $param);
            if (0 === $channel) {
                $setup[$name] = $value;
            } elseif ($param >= 19 && $param <= 63) {
                $channels[$channel]['eqs'][intdiv($param - 19, 5) + 1][$name] = $value;
            } else {
                $channels[$channel][$name] = $value;
            }
        }
        $inputs = $outputs = [];
        foreach ($channels as $channel => $values) {
            $values['delay_ms'] = round($this->delayMs($channel), 3);
            if ($channel <= 4) {
                $inputs[self::input($channel)] = $values;
            } else {
                $outputs[$channel - 4] = $values;
            }
        }

        return ['setup' => $setup, 'inputs' => $inputs, 'outputs' => $outputs];
    }

    /**
     * Channel and parameter of a path such as "out2.gain", "inA.mute", "out1.eq2.frequency" or "setup.air_temperature".
     *
     * @return array{int, int}
     */
    public static function address(string $path): array
    {
        if (!preg_match('/^(setup|in(a|b|c|sum)|out([1-6]))\.(?:eq([1-9])\.)?([a-z0-9_]+)$/i', trim($path), $m)) {
            throw new \InvalidArgumentException(\sprintf('Unknown path "%s", expected e.g. out2.gain, inA.mute, out1.eq2.frequency or setup.air_temperature.', $path));
        }
        $channel = match (true) {
            'setup' === strtolower($m[1]) => 0,
            '' !== $m[3] => (int) $m[3] + 4,
            default => ['a' => 1, 'b' => 2, 'c' => 3, 'sum' => 4][strtolower($m[2])],
        };
        $eq = '' === $m[4] ? null : (int) $m[4];
        foreach (self::addresses() as [$c, $param]) {
            if ($c !== $channel || self::name($c, $param) !== strtolower($m[5])) {
                continue;
            }
            $inEq = 0 !== $c && $param >= 19 && $param <= 63;
            if (null === $eq && !$inEq) {
                return [$c, $param];
            }
            if (null !== $eq && $inEq && intdiv($param - 19, 5) + 1 === $eq) {
                return [$c, $param];
            }
        }

        throw new \InvalidArgumentException(\sprintf('Unknown path "%s".', $path));
    }

    public static function path(int $channel, int $param): string
    {
        $prefix = match (true) {
            0 === $channel => 'setup',
            $channel <= 4 => 'in'.self::input($channel),
            default => 'out'.($channel - 4),
        };
        $eq = $param >= 19 && $param <= 63 && 0 !== $channel ? '.eq'.(intdiv($param - 19, 5) + 1) : '';

        return $prefix.$eq.'.'.self::name($channel, $param);
    }

    /**
     * Every (channel, parameter) the dump holds, setup first.
     *
     * @return list<array{int, int}>
     */
    public static function addresses(): array
    {
        static $addresses = null;

        return $addresses ??= array_map(
            static fn (string $key): array => array_map(intval(...), explode(':', $key)),
            array_keys(Tables::LOCATIONS),
        );
    }

    /**
     * @return array{group: string, param: int, name: string, type: string, values: ?string, min: int|float|null, max: int|float|null, step: int|float|null}
     */
    public static function definition(int $channel, int $param): array
    {
        $key = match (true) {
            0 === $channel => 'setup:'.$param,
            $param >= 19 && $param <= 63 => 'eq:'.(19 + ($param - 19) % 5),
            $param >= 64 && $channel >= 5 => 'output:'.$param,
            default => 'channel:'.$param,
        };

        return Tables::PARAMETERS[$key] ?? throw new \InvalidArgumentException(\sprintf('Channel %d has no parameter %d.', $channel, $param));
    }

    /**
     * Snake-case name of a parameter without "Is" and, in an EQ, without "EQ": "gain", "delay_on", "frequency".
     */
    private static function name(int $channel, int $param): string
    {
        $definition = self::definition($channel, $param);
        $name = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($definition['name'])), '_');
        $name = (string) preg_replace('/^is_/', '', $name);

        return 'eq' === $definition['group'] ? (string) preg_replace('/^eq_/', '', $name) : $name;
    }

    /**
     * Name of input channel 1..4: A, B, C, Sum.
     */
    private static function input(int $channel): string
    {
        return self::INPUTS[$channel - 1] ?? throw new \InvalidArgumentException(\sprintf('Channel %d is no input.', $channel));
    }

    /**
     * @return array{int, int, int, int, int, int, int}
     */
    private static function location(int $channel, int $param): array
    {
        return Tables::LOCATIONS[$channel.':'.$param] ?? throw new \InvalidArgumentException(\sprintf('Channel %d has no parameter %d.', $channel, $param));
    }

    /**
     * The entry of an enum, "#<raw>" for a raw value outside its list, so a readback never fails on one value.
     *
     * @param array{type: string, values: ?string} $definition
     */
    private static function label(array $definition, int $raw): float|string
    {
        $list = Tables::LISTS[(string) $definition['values']];
        if (!isset($list[$raw])) {
            return '#'.$raw;
        }

        return self::isNumericList($definition) ? (float) $list[$raw] : $list[$raw];
    }

    /**
     * @param array{values: ?string} $definition
     */
    private static function isNumericList(array $definition): bool
    {
        return \in_array($definition['values'], ['LOG_FREQUENCY_SCALE', 'EQ_Q_VALUES'], true);
    }
}
