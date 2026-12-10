<?php

namespace App\Tuning;

/**
 * Measured geometry of a tuning rig, the values derived from it and their uncertainty.
 *
 * The file holds every tape reading with one standard deviation and its basis (stated by the owner, assumed from
 * the tape, or planned and not yet measured). Derived values propagate that uncertainty to first order, treating
 * the readings as independent: σ_f² = Σ (∂f/∂x · σ_x)², the partial derivatives taken by central differences. A
 * derived value whose readings are still missing is left out and named by missing().
 *
 * Checks compare two ways to the same length, e.g. table gap plus table depth against the box front, and fail
 * when they differ by more than twice their combined uncertainty. That caught a tape reading 30 cm off.
 *
 * Coordinates: depth from the wall behind the speakers, mic on the centre line between the woofers, mic and
 * woofers at the same height. Lengths in cm, delays in ms, frequencies in Hz.
 */
final readonly class RigGeometry
{
    /** Sample rate of the tuning rigs, for path differences in samples */
    public const SAMPLE_RATE = 48000;

    /** Checks fail beyond this many combined standard deviations */
    public const CHECK_SIGMAS = 2.0;

    /**
     * @param array<string, array{value: ?float, uncertainty: float, basis: string, how: string}> $measured
     * @param list<string>                                                                        $assumptions
     */
    public function __construct(
        public string $rig,
        public array $measured,
        public array $assumptions = [],
    ) {
    }

    public static function fromFile(string $path): self
    {
        $json = file_get_contents($path);
        if (false === $json) {
            throw new \RuntimeException(\sprintf('Cannot read %s', $path));
        }

        return self::fromArray(json_decode($json, true, flags: \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $measured = [];
        foreach ($data['measured'] ?? [] as $key => $entry) {
            if (!isset($entry['uncertainty'], $entry['basis']) || !\in_array($entry['basis'], ['stated', 'assumed', 'planned'], true)) {
                throw new \InvalidArgumentException(\sprintf('Measurement %s needs an uncertainty and a basis of stated, assumed or planned', $key));
            }
            $measured[$key] = [
                'value' => null === ($entry['value'] ?? null) ? null : (float) $entry['value'],
                'uncertainty' => (float) $entry['uncertainty'],
                'basis' => $entry['basis'],
                'how' => (string) ($entry['how'] ?? ''),
            ];
        }

        return new self((string) ($data['rig'] ?? ''), $measured, array_values($data['assumptions'] ?? []));
    }

    /**
     * Keys of readings without a value.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        return array_keys(array_filter($this->measured, static fn (array $m): bool => null === $m['value']));
    }

    /**
     * Derived values whose readings are all present, in a fixed order.
     *
     * @return list<array{name: string, value: float, uncertainty: float, unit: string, formula: string}>
     */
    public function derived(): array
    {
        $rows = [];
        foreach (self::definitions(isset($this->measured['woofer.spacing'])) as [$name, $unit, $formula, $keys, $f]) {
            $result = $this->propagate($f, $keys);
            if (null !== $result) {
                $rows[] = ['name' => $name, 'value' => $result[0], 'uncertainty' => $result[1], 'unit' => $unit, 'formula' => $formula];
            }
        }

        return $rows;
    }

    /**
     * Pairs of readings that must agree, each with its difference and limit.
     *
     * @return list<array{name: string, difference: float, limit: float, ok: bool}>
     */
    public function checks(): array
    {
        $rows = [];
        foreach (['left', 'right'] as $side) {
            $result = $this->propagate(
                static fn (array $v): float => $v["wall_to_table_back.$side"] + $v['table.depth'] - $v["wall_to_box_front.$side"],
                ["wall_to_table_back.$side", 'table.depth', "wall_to_box_front.$side"],
            );
            if (null === $result) {
                continue;
            }
            $limit = self::CHECK_SIGMAS * $result[1];
            $rows[] = [
                'name' => "$side: wall to table back + table depth = wall to box front",
                'difference' => $result[0],
                'limit' => $limit,
                'ok' => abs($result[0]) <= $limit,
            ];
        }

        return $rows;
    }

    /**
     * Value and first-order standard deviation of $f over the readings $keys, or null while one is missing.
     *
     * @param \Closure(array<string, float>): float $f
     * @param list<string>                          $keys
     *
     * @return array{float, float}|null
     */
    public function propagate(\Closure $f, array $keys): ?array
    {
        $values = [];
        foreach ($keys as $key) {
            if (!isset($this->measured[$key])) {
                throw new \InvalidArgumentException(\sprintf('Unknown measurement %s', $key));
            }
            if (null === $this->measured[$key]['value']) {
                return null;
            }
            $values[$key] = $this->measured[$key]['value'];
        }

        $value = $f($values);
        $variance = 0.0;
        foreach ($keys as $key) {
            $sigma = $this->measured[$key]['uncertainty'];
            if ($sigma <= 0.0) {
                continue;
            }
            $step = $sigma * 1e-3;
            $up = $values;
            $down = $values;
            $up[$key] += $step;
            $down[$key] -= $step;
            $slope = ($f($up) - $f($down)) / (2 * $step);
            $variance += ($slope * $sigma) ** 2;
        }

        return [$value, sqrt($variance)];
    }

    /**
     * Speed of sound in cm per ms at a temperature in °C.
     */
    public static function soundSpeed(float $celsius): float
    {
        return (331.3 + 0.606 * $celsius) / 10;
    }

    /**
     * Name, unit, formula text, readings and function of every derived value.
     *
     * @param bool $taped the geometry has a taped woofer.spacing (boxes not in the table corners); Out2 stays in
     *                    the right front corner and the pair centre moves toward it
     *
     * @return list<array{string, string, string, list<string>, \Closure(array<string, float>): float}>
     */
    private static function definitions(bool $taped = false): array
    {
        $fromSide = static fn (array $v): float => $v['box.width'] - $v['woofer.from_inner_side_inside'] - $v['box.side_wall'];
        $spacing = static fn (array $v): float => $taped ? $v['woofer.spacing'] : $v['table.width'] - 2 * $fromSide($v);
        $offset = static fn (array $v): float => $v['table.width'] / 2 - $fromSide($v) - $spacing($v) / 2;
        $front = static fn (array $v): float => ($v['wall_to_box_front.left'] + $v['wall_to_box_front.right']) / 2;
        $height = static fn (array $v): float => $v['table.height'] + $v['woofer.above_table'];
        $direct = static fn (array $v): float => hypot($v['mic.in_front'], $spacing($v) / 2);
        $speed = static fn (array $v): float => self::soundSpeed($v['room.temperature']);
        $delay = static fn (\Closure $extra): \Closure => static fn (array $v): float => $extra($v) / $speed($v);
        $mode = static fn (string $key): \Closure => static fn (array $v): float => $speed($v) * 1000 / (2 * $v[$key] / 100) / 100;

        $side = ['box.width', 'woofer.from_inner_side_inside', 'box.side_wall'];
        $span = $taped ? [...$side, 'table.width', 'woofer.spacing'] : [...$side, 'table.width'];
        $fronts = ['wall_to_box_front.left', 'wall_to_box_front.right'];
        $heights = ['table.height', 'woofer.above_table'];
        $path = [...$span, 'mic.in_front'];

        $floor = static fn (array $v): float => hypot($direct($v), 2 * $height($v)) - $direct($v);
        $ceiling = static fn (array $v): float => hypot($direct($v), 2 * ($v['room.ceiling'] - $height($v))) - $direct($v);
        $behindSpeakers = static fn (array $v): float => hypot($v['mic.in_front'] + 2 * $front($v), $spacing($v) / 2) - $direct($v);
        $behindMic = static fn (array $v): float => hypot($v['mic.in_front'] + 2 * ($v['room.depth'] - $front($v) - $v['mic.in_front']), $spacing($v) / 2) - $direct($v);
        $rightWall = static fn (array $v): float => hypot(
            2 * $v['table_side_to_wall.right'] + $v['table.width'] - 2 * $offset($v) - $spacing($v) / 2,
            $v['mic.in_front'],
        ) - $direct($v);
        $leftWall = static fn (array $v): float => hypot(
            2 * $v['table_side_to_wall.left'] + $v['table.width'] + 2 * $offset($v) - $spacing($v) / 2,
            $v['mic.in_front'],
        ) - $direct($v);
        $width = static fn (array $v): float => $v['table_side_to_wall.left'] + $v['table.width'] + $v['table_side_to_wall.right'];

        $mics = ['mic.to_woofer.out1', 'mic.to_woofer.out2'];

        return [
            ['box bottom wall', 'cm', 'woofer above table − woofer from inside bottom', ['woofer.above_table', 'woofer.from_bottom_inside'],
                static fn (array $v): float => $v['woofer.above_table'] - $v['woofer.from_bottom_inside']],
            ['woofer from table side edge', 'cm', 'box width − woofer from inside inner side − side wall', $side, $fromSide],
            ['woofer spacing', 'cm', $taped ? 'taped woofer centre to centre' : 'table width − 2 × woofer from table side edge', $span, $spacing],
            ['woofer height above floor', 'cm', 'table height + woofer above table', $heights, $height],
            ['box front from wall behind, mean', 'cm', '(left + right) / 2', $fronts, $front],
            ['box fronts, right behind left', 'cm', 'left − right', $fronts,
                static fn (array $v): float => $v['wall_to_box_front.left'] - $v['wall_to_box_front.right']],
            ['mic from wall behind speakers', 'cm', 'box front mean + mic in front', [...$fronts, 'mic.in_front'],
                static fn (array $v): float => $front($v) + $v['mic.in_front']],
            ['mic to wall behind mic', 'cm', 'room depth − mic from wall behind speakers', [...$fronts, 'mic.in_front', 'room.depth'],
                static fn (array $v): float => $v['room.depth'] - $front($v) - $v['mic.in_front']],
            ['mic to each woofer, planned', 'cm', '√(in front² + (spacing / 2)²)', $path, $direct],
            ['mic angle off each box axis', '°', 'atan(spacing / 2 / in front)', $path,
                static fn (array $v): float => rad2deg(atan($spacing($v) / 2 / $v['mic.in_front']))],
            ['path change per cm of mic off-centre', 'cm/cm', '2 × sin(angle)', $path,
                static fn (array $v): float => 2 * $spacing($v) / 2 / $direct($v)],
            ['room width', 'cm', 'left gap + table width + right gap', ['table_side_to_wall.left', 'table.width', 'table_side_to_wall.right'], $width],
            ['floor reflection', 'ms', 'mirror source below the floor', [...$path, ...$heights, 'room.temperature'], $delay($floor)],
            ['wall behind speakers reflection', 'ms', 'mirror source behind the wall', [...$path, ...$fronts, 'room.temperature'], $delay($behindSpeakers)],
            ['ceiling reflection', 'ms', 'mirror source above the ceiling', [...$path, ...$heights, 'room.ceiling', 'room.temperature'], $delay($ceiling)],
            ['right wall reflection of Out2', 'ms', 'mirror source beyond the right wall', [...$path, 'table_side_to_wall.right', 'room.temperature'], $delay($rightWall)],
            ['left wall reflection of Out1', 'ms', 'mirror source beyond the left wall', [...$path, 'table_side_to_wall.left', 'room.temperature'], $delay($leftWall)],
            ['wall behind mic reflection', 'ms', 'mirror source beyond the opposite wall', [...$path, ...$fronts, 'room.depth', 'room.temperature'], $delay($behindMic)],
            ['first room mode, width', 'Hz', 'c / (2 × width)', ['table_side_to_wall.left', 'table.width', 'table_side_to_wall.right', 'room.temperature'],
                static fn (array $v): float => $speed($v) * 1000 / (2 * $width($v) / 100) / 100],
            ['first room mode, depth', 'Hz', 'c / (2 × depth)', ['room.depth', 'room.temperature'], $mode('room.depth')],
            ['first room mode, height', 'Hz', 'c / (2 × ceiling)', ['room.ceiling', 'room.temperature'], $mode('room.ceiling')],
            ['mic to Out1 − mic to Out2', 'cm', 'difference of the two taped mic distances', $mics,
                static fn (array $v): float => $v['mic.to_woofer.out1'] - $v['mic.to_woofer.out2']],
            ['Out1 arrives later than Out2', 'samples', '(mic to Out1 − mic to Out2) / c × 48 kHz', [...$mics, 'room.temperature'],
                static fn (array $v): float => ($v['mic.to_woofer.out1'] - $v['mic.to_woofer.out2']) / $speed($v) * self::SAMPLE_RATE / 1000],
            ['mic off-centre toward Out2', 'cm', '(mic to Out1² − mic to Out2²) / (2 × spacing)', [...$mics, ...$span],
                static fn (array $v): float => ($v['mic.to_woofer.out1'] ** 2 - $v['mic.to_woofer.out2'] ** 2) / (2 * $spacing($v))],
        ];
    }
}
