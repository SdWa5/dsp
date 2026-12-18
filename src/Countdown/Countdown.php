<?php

namespace App\Countdown;

/**
 * The chimes before a take, so the person measuring can leave the room and knows when it starts, and the two
 * chimes after it. The schedule follows tools/hall/countdown.sh: the gaps between the chimes, counted back from the
 * start, the hall's 15, 8, 4, 2 and 1 s by default; every third chime and the last are loud, the others quiet.
 * The chime, the wait and the clock are closures, so tests neither play nor wait.
 */
final class Countdown
{
    /** Seconds between the two end chimes */
    public const END_GAP = 1.0;

    /**
     * @param \Closure(int|null, bool): void $chime plays one chime, with the seconds left until the start (null for
     *                                              an end chime) and whether it is loud
     * @param \Closure(float): void          $wait  waits that many seconds
     * @param \Closure(): float              $clock seconds of a monotonic clock
     */
    public function __construct(
        private readonly \Closure $chime,
        private readonly \Closure $wait,
        private readonly \Closure $clock,
    ) {
    }

    /**
     * The chimes of a lead of $lead seconds in order, each with the seconds left until the start. With the gaps
     * 15, 8, 4, 2, 1 a lead of 30 s chimes at 30, 15, 7, 3, 1 and 0 s; a longer lead repeats the first gap before
     * them and a shorter one starts later in the pattern, always with a chime at the lead itself. Counted from the
     * first, every third chime (1, 4, 7, …) and the last are loud. Without gaps the lead is one gap.
     *
     * @param list<int> $gaps
     *
     * @return list<array{remaining: int, loud: bool}>
     */
    public static function schedule(int $lead, array $gaps): array
    {
        if ($lead <= 0) {
            return [];
        }
        $points = [0];
        foreach (array_reverse($gaps) as $gap) {
            $points[] = $points[\count($points) - 1] + $gap;
        }
        while ($points[\count($points) - 1] < $lead) {
            $points[] = $points[\count($points) - 1] + ($gaps[0] ?? $lead);
        }
        $points = [...array_filter($points, static fn (int $point): bool => $point < $lead), $lead];
        rsort($points);
        $cues = [];
        foreach ($points as $i => $remaining) {
            $cues[] = ['remaining' => $remaining, 'loud' => 1 === ($i + 1) % 3 || $i === \count($points) - 1];
        }

        return $cues;
    }

    /**
     * Plays the countdown of $lead seconds and returns with its last chime, when the take should start.
     *
     * @param list<int> $gaps
     */
    public function run(int $lead, array $gaps): void
    {
        $start = ($this->clock)();
        foreach (self::schedule($lead, $gaps) as $cue) {
            $left = $start + $lead - $cue['remaining'] - ($this->clock)();
            if ($left > 0) {
                ($this->wait)($left);
            }
            ($this->chime)($cue['remaining'], $cue['loud']);
        }
    }

    /**
     * Two loud chimes END_GAP apart: the takes are done.
     */
    public function end(): void
    {
        ($this->chime)(null, true);
        ($this->wait)(self::END_GAP);
        ($this->chime)(null, true);
    }
}
