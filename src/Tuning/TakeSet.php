<?php

namespace App\Tuning;

use App\Measurement\Levels;
use App\Measurement\Transfer;

/**
 * The shots of one take with their transfer functions on one time base, see Rig.
 */
final readonly class TakeSet
{
    /**
     * @param non-empty-list<Shot>     $shots
     * @param non-empty-list<Transfer> $transfers one per shot
     * @param non-empty-list<Levels>   $levels    the recorded mic channel per shot
     * @param list<string>             $warnings
     * @param array<string, string>    $files     recording, playback and JSON paths
     */
    public function __construct(
        public array $shots,
        public array $transfers,
        public array $levels,
        public array $warnings = [],
        public array $files = [],
    ) {
    }

    /**
     * Delay of shot $k minus that of shot $base in ms, null when one of them has no clear peak.
     */
    public function relativeDelayMs(int $k, int $base = 0): ?float
    {
        $a = $this->transfers[$k]->delayMs();
        $b = $this->transfers[$base]->delayMs();

        return null === $a || null === $b ? null : $a - $b;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $shots = [];
        foreach ($this->shots as $k => $shot) {
            $shots[] = [
                'label' => $shot->label,
                'outputs' => $shot->outputs,
                'levels' => $this->levels[$k]->toArray(),
                'relative_delay_ms' => null === ($ms = $this->relativeDelayMs($k)) ? null : round($ms, 4),
                'transfer' => $this->transfers[$k]->toArray(),
                'points' => $this->transfers[$k]->points(),
            ];
        }

        return ['shots' => $shots, 'warnings' => $this->warnings, 'files' => $this->files];
    }
}
