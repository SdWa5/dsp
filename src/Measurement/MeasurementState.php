<?php

namespace App\Measurement;

/**
 * What the editor's state light shows. "measuring" while a test signal plays (a measurement holds its lock) or a
 * take records (any arecord on the machine except the analyzer's own live capture): a take, a noise capture, an
 * Auto EQ shot, a tuning shot or `measure`. "listening" while the realtime analyzer's own live capture holds the
 * audio interface. Both can hold at once; the analyzer's follow mode alone holds nothing.
 */
final class MeasurementState
{
    /** Process names that record. */
    public const COMMANDS = ['arecord'];

    /**
     * @param Analyzer|null $analyzer the realtime analyzer whose live capture and measurement lock probe count; null
     *                                counts every arecord as a take
     */
    public function __construct(private readonly string $proc = '/proc', private readonly ?Analyzer $analyzer = null)
    {
    }

    /**
     * @return array{measuring: bool, listening: bool, captures: list<array{pid: int, command: string, analyzer: bool}>}
     */
    public function status(): array
    {
        $live = $this->analyzer?->livePid();
        $captures = [];
        foreach (glob($this->proc.'/[0-9]*/comm') ?: [] as $file) {
            $command = trim((string) @file_get_contents($file));
            if (\in_array($command, self::COMMANDS, true)) {
                $pid = (int) basename(\dirname($file));
                $captures[] = ['pid' => $pid, 'command' => $command, 'analyzer' => $pid === $live];
            }
        }
        usort($captures, static fn (array $a, array $b): int => $a['pid'] <=> $b['pid']);
        $takes = array_filter($captures, static fn (array $capture): bool => !$capture['analyzer']);

        return [
            'measuring' => [] !== $takes || true === $this->analyzer?->lockHeld(),
            'listening' => \in_array(true, array_column($captures, 'analyzer'), true),
            'captures' => $captures,
        ];
    }
}
