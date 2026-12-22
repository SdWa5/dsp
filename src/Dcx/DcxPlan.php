<?php

namespace App\Dcx;

/**
 * A write to a DCX2496 as it is shown before it happens: the state it starts from, the one it reaches and the
 * values that differ.
 */
final readonly class DcxPlan
{
    /**
     * @param list<array{int, int, int}> $changes channel, parameter, raw value
     */
    public function __construct(
        public DcxState $current,
        public DcxState $target,
        public array $changes,
    ) {
    }

    /**
     * @return list<array{path: string, now: string, write: string}>
     */
    public function rows(): array
    {
        return array_map(fn (array $c): array => [
            'path' => DcxState::path($c[0], $c[1]),
            'now' => self::show($this->current->value($c[0], $c[1])),
            'write' => self::show(DcxState::fromRaw(...$c)),
        ], $this->changes);
    }

    /**
     * The links that are on in the target, by path.
     *
     * @return list<string>
     */
    public function links(): array
    {
        return Dcx::links($this->target);
    }

    private static function show(bool|float|string $value): string
    {
        return (string) json_encode($value);
    }
}
