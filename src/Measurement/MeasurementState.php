<?php

namespace App\Measurement;

/**
 * Whether a measurement records right now: any arecord process on the machine, whether a take, a noise capture,
 * an Auto EQ shot or the analyzer started it. The editor's state light polls it.
 */
final class MeasurementState
{
    /** Process names that record. */
    public const COMMANDS = ['arecord'];

    public function __construct(private readonly string $proc = '/proc')
    {
    }

    /**
     * @return array{measuring: bool, captures: list<array{pid: int, command: string}>}
     */
    public function status(): array
    {
        $captures = [];
        foreach (glob($this->proc.'/[0-9]*/comm') ?: [] as $file) {
            $command = trim((string) @file_get_contents($file));
            if (\in_array($command, self::COMMANDS, true)) {
                $captures[] = ['pid' => (int) basename(\dirname($file)), 'command' => $command];
            }
        }
        usort($captures, static fn (array $a, array $b): int => $a['pid'] <=> $b['pid']);

        return ['measuring' => [] !== $captures, 'captures' => $captures];
    }
}
