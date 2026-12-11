<?php

namespace App\Tuning;

/**
 * Runs take series over speaker × mic cells of the laptop rig unattended, and retakes a take that a passing room
 * noise disturbed (see RoomNoise). Per take: fans to full for the settle time, then low (a quiet, constant
 * background), the mixer cell, a listen, the take, a second listen, fans back to full. The worst of both listens
 * and the take's own lead noise against the mic's floor decides. A disturbed take is kept: its files get the
 * suffix .DISTURBED-room-noise-<try> and the take runs again under its name, at most $retries times.
 *
 * Every side effect is a closure, so the series logic is tested without sound card, fans or clock.
 */
final class Runner
{
    public const FAN_FULL = 255;
    public const FAN_LOW = 102;

    /**
     * @param \Closure(string, int): TakeSet                             $take   takes the name with the seed, see TuneCommand
     * @param \Closure(string): (list<array{hz: float, db: float}>|null) $listen records the room into the path, RoomNoise::octaves()
     * @param \Closure(string, string): void                             $mixer  sets the cell, see MixerCell::apply()
     * @param \Closure(int): void                                        $fan    sets the fans' PWM, 0..255
     * @param \Closure(int): void                                        $sleep  waits seconds
     * @param \Closure(string): void                                     $log
     */
    public function __construct(
        private readonly string $directory,
        private readonly \Closure $take,
        private readonly \Closure $listen,
        private readonly \Closure $mixer,
        private readonly \Closure $fan,
        private readonly \Closure $sleep,
        private readonly \Closure $log,
    ) {
    }

    /**
     * The takes of every cell and seed, named by $pattern with {speakers}, {mic} and {seed} filled in.
     *
     * @param list<array{0: string, 1: string}> $cells speakers and mic, see MixerCell
     * @param list<int>                         $seeds
     *
     * @return list<array{take: string, speakers: string, mic: string, seed: int}>
     */
    public static function plan(array $cells, array $seeds, string $pattern): array
    {
        $plan = [];
        foreach ($cells as [$speakers, $mic]) {
            foreach ($seeds as $seed) {
                $take = strtr($pattern, ['{speakers}' => $speakers, '{mic}' => $mic, '{seed}' => (string) $seed]);
                $plan[] = ['take' => $take, 'speakers' => $speakers, 'mic' => $mic, 'seed' => $seed];
            }
        }

        return $plan;
    }

    /**
     * Runs named takes in order; a caller with its own names (e.g. cmp-* takes) passes its own plan.
     *
     * @param list<array{take: string, speakers: string, mic: string, seed: int}> $plan   see plan(); the mixer closure gets speakers and mic
     * @param array<string, list<array{hz: float, db: float}>>                    $floors quiet noise per mic; a mic without one takes
     *                                                                                    its first take's readings as the floor
     *
     * @return list<array{take: string, state: string, tries: int, excess: array{db: float, hz: float}|null, snr: float|null}>
     *                                                                                                                         state: ok, unseeded, disturbed, dead or exists
     */
    public function run(array $plan, array $floors, int $settle, int $retries, int $wait): array
    {
        $rows = [];
        foreach ($plan as ['take' => $name, 'speakers' => $speakers, 'mic' => $mic, 'seed' => $seed]) {
            if (file_exists($this->directory.'/'.$name.'.json')) {
                ($this->log)(\sprintf('%s exists, skipped.', $name));
                $rows[] = ['take' => $name, 'state' => 'exists', 'tries' => 0, 'excess' => null, 'snr' => null];
                continue;
            }
            for ($try = 1;; ++$try) {
                $row = $this->once($speakers, $mic, $seed, $name, $try, $settle, $floors);
                if ('disturbed' !== $row['state'] || $try > $retries) {
                    break;
                }
                ($this->log)(\sprintf('%s disturbed (%+.1f dB at %.0f Hz), retake %d of %d in %d s.', $name, $row['excess']['db'] ?? 0.0, $row['excess']['hz'] ?? 0.0, $try, $retries, $wait));
                ($this->sleep)($wait);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * One try of a take; lowers the mic's floor in $floors when it is clean.
     *
     * @param array<string, list<array{hz: float, db: float}>> $floors
     *
     * @return array{take: string, state: string, tries: int, excess: array{db: float, hz: float}|null, snr: float|null}
     */
    private function once(string $speakers, string $mic, int $seed, string $name, int $try, int $settle, array &$floors): array
    {
        ($this->fan)(self::FAN_FULL);
        ($this->sleep)($settle);
        ($this->fan)(self::FAN_LOW);
        ($this->sleep)(2);
        ($this->mixer)($speakers, $mic);
        $base = $this->directory.'/'.$name;
        $before = ($this->listen)($base.'.room-before.wav');
        try {
            $set = ($this->take)($name, $seed);
        } finally {
            $after = ($this->listen)($base.'.room-after.wav');
            ($this->fan)(self::FAN_FULL);
        }
        $readings = array_values(array_filter([$before, $after, $set->noise]));
        $floor = $floors[$mic] ?? null;
        $excess = null;
        foreach ($readings as $reading) {
            $worst = null === $floor ? null : RoomNoise::excess($reading, $floor);
            if (null !== $worst && (null === $excess || $worst['db'] > $excess['db'])) {
                $excess = $worst;
            }
        }
        $disturbed = null !== $excess && $excess['db'] > RoomNoise::DISTURBED_DB;
        $best = Snr::best($set->snr);
        $state = match (true) {
            $disturbed => 'disturbed',
            Snr::dead($set->snr) => 'dead',
            null === $floor => 'unseeded',
            default => 'ok',
        };
        TakeContext::merge($set->files['json'] ?? $base.'.json', ['room' => [
            'before' => $before,
            'after' => $after,
            'floor' => $floor,
            'excess' => $excess,
            'limit_db' => RoomNoise::DISTURBED_DB,
            'try' => $try,
            'state' => $state,
        ]]);
        if ($disturbed) {
            $this->flag($name, $try);
        } else {
            foreach ($readings as $reading) {
                $floor = RoomNoise::floor($floor, $reading);
            }
            if (null !== $floor) {
                $floors[$mic] = $floor;
            }
        }
        ($this->log)(\sprintf('%s try %d: %s%s.', $name, $try, $state, null === $excess ? '' : \sprintf(', %+.1f dB at %.0f Hz over the floor', $excess['db'], $excess['hz'])));

        return ['take' => $name, 'state' => $state, 'tries' => $try, 'excess' => $excess, 'snr' => [] === $best ? null : min($best)];
    }

    /**
     * Renames every file of the take to <name>.DISTURBED-room-noise-<try>.<rest>, so a retake can use the name.
     */
    private function flag(string $name, int $try): void
    {
        $prefix = $this->directory.'/'.$name.'.';
        foreach (glob($prefix.'*') ?: [] as $path) {
            $rest = substr($path, \strlen($prefix));
            if (str_starts_with($rest, 'DISTURBED-')) {
                continue;
            }
            $target = \sprintf('%sDISTURBED-room-noise-%d.%s', $prefix, $try, $rest);
            if (file_exists($target) || !rename($path, $target)) {
                throw new \RuntimeException(\sprintf('Cannot flag %s as %s.', $path, $target));
            }
        }
    }
}
