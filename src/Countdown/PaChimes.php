<?php

namespace App\Countdown;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Measurement\Fade;
use App\Measurement\Playback;
use App\Measurement\Solo;
use App\Measurement\TestTone;
use App\Protocol\Channel;
use App\Protocol\Commands;
use App\Protocol\Frame;
use App\Protocol\Scale;
use App\Tuning\Settle;

/**
 * Chimes on the PA: the 8x8's sine test tone on the chosen outputs, everyone in the hall hears them.
 *
 * One session is one Playback run, so the countdown takes the measurement lock, saves the restore file first, pauses
 * the riders and leaves the 8x8 exactly as it found it, also when it fails or is interrupted. The outputs are planned
 * as a measurement's (Solo): named outputs play alone with the others muted, none named plays every routed and
 * unmuted output, each at its own gain plus the trim. They hold at Fade::FLOOR_DB while the tone runs, set ahead of
 * the tone by Playback::QUIET, so the tone starts and stops without a pop. A chime steps the gains up in dB from the
 * floor to the trimmed gain plus the loud or quiet level, holds and decays back to the floor, one write per step,
 * each taken by the device before the next.
 */
final class PaChimes implements Chimes
{
    /** Seconds per gain step */
    public const STEP = 0.05;
    /** Shares of the way from the floor up to the chime level, one step each */
    public const UP = [0.5, 1.0];
    /** Seconds the chime holds its level after the last step up */
    public const HOLD = 0.15;
    /** Shares of the way on the decay back to the floor, one step each */
    public const DOWN = [0.875, 0.75, 0.625, 0.5, 0.375, 0.25, 0.125, 0.0];

    /**
     * @param non-empty-list<int>|null      $outputs  output channels, null for every routed and unmuted one
     * @param (\Closure(string): void)|null $progress gets the notes and warnings of the plan
     */
    public function __construct(
        private readonly BridgeClient $bridge,
        private readonly Playback $playback,
        private readonly ?array $outputs,
        private readonly float $trim,
        private readonly TestTone $tone,
        private readonly float $loud,
        private readonly float $quiet,
        private readonly ?\Closure $progress = null,
    ) {
        if (TestTone::SINE !== $tone->mode) {
            throw new \InvalidArgumentException('The PA chime plays a sine.');
        }
    }

    public function session(\Closure $body): void
    {
        $this->playback->exclusive(function () use ($body): void {
            Settle::wait($this->bridge);
            $state = $this->bridge->request('state');
            if (!\is_array($state)) {
                throw new BridgeException('The bridge sent no device state.', 409);
            }
            $solo = Solo::plan($state, $this->outputs, $this->trim);
            if ([] === $solo->levels) {
                throw new \InvalidArgumentException('No output is routed and unmuted, so the PA chime has nothing to play. Name its outputs in the countdown settings.');
            }
            foreach ([...$solo->notes, ...$solo->warnings] as $line) {
                ($this->progress ?? static function (string $line): void {})($line);
            }
            $this->playback->run(
                $solo->setup,
                $this->tone,
                $solo->original,
                $solo->restore,
                0.0,
                function () use ($body, $solo): void {
                    $body(function (bool $loud) use ($solo): void {
                        foreach (self::ramp($solo->levels, $loud ? $this->loud : $this->quiet) as [$frames, $seconds]) {
                            $this->playback->apply($frames, $seconds);
                        }
                    });
                },
                self::floor($solo->levels),
            );
        });
    }

    public function describe(): string
    {
        return \sprintf('the PA, %s on %s at %+.0f dB', $this->tone->label(), null === $this->outputs ? 'every routed output' : implode(', ', array_map(Channel::label(...), $this->outputs)), $this->trim);
    }

    /**
     * The writes of one chime, each with the seconds it lasts: up from the floor to $db above each output's level
     * during the countdown, a hold, and the decay back to exactly the floor.
     *
     * @param array<int, array{raw: int, during: int}> $levels see Solo::$levels
     *
     * @return list<array{list<Frame>, float}>
     */
    public static function ramp(array $levels, float $db): array
    {
        $at = static function (float $share) use ($levels, $db): array {
            $frames = [];
            foreach ($levels as $channel => $level) {
                $peak = max(Fade::FLOOR_DB, Scale::gainToDb($level['during']) + $db);
                $frames[] = Commands::gain($channel, Scale::dbToGain(Fade::FLOOR_DB + ($peak - Fade::FLOOR_DB) * $share));
            }

            return $frames;
        };
        $steps = [];
        foreach (self::UP as $n => $share) {
            $steps[] = [$at($share), self::STEP + ($n === \count(self::UP) - 1 ? self::HOLD : 0.0)];
        }
        foreach (self::DOWN as $share) {
            $steps[] = [$at($share), self::STEP];
        }

        return $steps;
    }

    /**
     * The fade that holds the played outputs at the floor from the setup on and puts their own gains back with the
     * restore. It has no steps of its own, the chimes step.
     *
     * @param array<int, array{raw: int, during: int}> $levels
     */
    public static function floor(array $levels): Fade
    {
        $floor = Scale::dbToGain(Fade::FLOOR_DB);

        return new Fade(
            array_map(static fn (int $channel): Frame => Commands::gain($channel, $floor), array_keys($levels)),
            [],
            [],
            array_map(static fn (int $channel, array $level): Frame => Commands::gain($channel, $level['raw']), array_keys($levels), $levels),
            0.0,
        );
    }
}
