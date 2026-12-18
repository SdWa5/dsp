<?php

namespace App\Countdown;

use App\Bridge\BridgeException;
use App\Measurement\Interrupt;
use App\Measurement\Interrupted;
use App\Measurement\Playback;

/**
 * Plays the countdown of one set of settings around a take: start() before it, end() after it, test() for the
 * editor's Test button. Each runs under the bridge's measurement lock, so no measurement starts while chimes sound,
 * and refuses with a 409 while a recording runs (see MeasurementState), so a chime never lands in a take.
 *
 * With a CountdownState, every open editor page shows the run: the countdown, then the take while it records, then
 * its end. The overlay's Cancel reaches the Interrupt the factory set up, so a cancelled countdown throws Interrupted
 * before the take plays, with the outputs of the PA chimes put back.
 */
final class CountdownPlayer
{
    private const SLICE = 0.1;

    /** @var \Closure(float): void */
    private readonly \Closure $wait;
    /** @var \Closure(): float */
    private readonly \Closure $clock;
    private bool $started = false;
    /** Id of the run in the CountdownState that start() began */
    private ?string $run = null;

    /**
     * @param (\Closure(): bool)|null       $busy     true while a recording runs
     * @param (\Closure(string): void)|null $progress gets a line per countdown and what goes wrong at the end
     * @param (\Closure(float): void)|null  $wait     waits; by default in slices that end at an interrupt
     * @param (\Closure(): float)|null      $clock    seconds of a monotonic clock
     */
    public function __construct(
        public readonly CountdownSettings $settings,
        private readonly Chimes $chimes,
        private readonly Playback $playback,
        private readonly ?Speech $speech = null,
        private readonly ?\Closure $busy = null,
        private readonly ?Interrupt $interrupt = null,
        private readonly ?\Closure $progress = null,
        ?\Closure $wait = null,
        ?\Closure $clock = null,
        private readonly ?CountdownState $state = null,
    ) {
        $this->wait = $wait ?? function (float $seconds): void {
            $end = microtime(true) + $seconds;
            while (($left = $end - microtime(true)) > 0) {
                if ($this->interrupt?->triggered()) {
                    throw new Interrupted('Interrupted during the countdown.');
                }
                usleep((int) (1e6 * min(self::SLICE, $left)));
            }
        };
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    /**
     * The countdown before the take $name; nothing with a lead of 0, neither sound nor overlay. Once it played, the
     * take counts as started, so end() chimes after it, and the overlay shows it recording for $seconds when known.
     * A refused or failed countdown starts nothing; a cancelled one throws Interrupted. $detached says that the takes
     * run in other processes, as after sdwa5-dsp:countdown start.
     */
    public function start(string $name = '', ?float $seconds = null, bool $detached = false): void
    {
        if (0 !== $this->settings->lead) {
            $this->refuseWhileBusy();
            $this->run = $this->state?->begin($name, $this->settings->lead, $this->settings->overlay(), $detached);
            try {
                $this->play(
                    \sprintf('Countdown of %d s on %s.', $this->settings->lead, $this->chimes->describe()),
                    fn (Countdown $countdown) => $countdown->run($this->settings->lead, $this->settings->gaps),
                );
            } catch (\Throwable $e) {
                $this->abandon($e);

                throw $e;
            }
            if (null !== $this->run) {
                $this->state?->measuring($this->run, $seconds);
            }
        }
        $this->started = true;
    }

    /**
     * The end chimes after a take that start() began, or with $force after takes of another process, when they are
     * on. A failure is reported through the progress and never thrown, so it cannot hide the take's own result.
     *
     * @return bool false when the chimes failed
     */
    public function end(bool $force = false): bool
    {
        if (null !== $this->run || $force) {
            $this->state?->finish($this->run, true === $this->interrupt?->triggered());
            $this->run = null;
        }
        if (!($this->started || $force) || !$this->settings->end) {
            return true;
        }
        $this->started = false;
        try {
            $this->play(\sprintf('End chimes on %s.', $this->chimes->describe()), static fn (Countdown $countdown) => $countdown->end());
        } catch (BridgeException|\RuntimeException|\InvalidArgumentException $e) {
            $this->say(\sprintf('The end chimes did not play: %s', $e->getMessage()));

            return false;
        }

        return true;
    }

    /**
     * The countdown once, as before a take, and the end chimes when they are on. A lead of 0 plays the whole pattern,
     * so the test also works while the countdown is off.
     */
    public function test(): void
    {
        $lead = 0 === $this->settings->lead ? (int) array_sum($this->settings->gaps) : $this->settings->lead;
        $this->refuseWhileBusy();
        $this->run = $this->state?->begin('Countdown test', $lead, $this->settings->overlay());
        try {
            $this->play(
                \sprintf('Test countdown of %d s on %s.', $lead, $this->chimes->describe()),
                function (Countdown $countdown) use ($lead): void {
                    $countdown->run($lead, $this->settings->gaps);
                    if ($this->settings->end) {
                        ($this->wait)(Countdown::END_GAP);
                        $countdown->end();
                    }
                },
            );
        } catch (\Throwable $e) {
            $this->abandon($e);

            throw $e;
        }
        if (null !== $this->run) {
            $this->state?->finish($this->run);
            $this->run = null;
        }
    }

    /**
     * Ends the overlay of a countdown that did not get to its take: as cancelled after an interrupt, at once after
     * anything else, which the caller reports.
     */
    private function abandon(\Throwable $e): void
    {
        if (null !== $this->run) {
            if ($e instanceof Interrupted) {
                $this->state?->finish($this->run, true);
            } else {
                $this->state?->drop($this->run);
            }
            $this->run = null;
        }
    }

    private function refuseWhileBusy(): void
    {
        if (null !== $this->busy && ($this->busy)()) {
            throw new BridgeException('A recording runs, so the countdown does not play.', 409);
        }
    }

    /**
     * @param \Closure(Countdown): void $what
     */
    private function play(string $line, \Closure $what): void
    {
        $this->refuseWhileBusy();
        $this->say($line);
        $this->playback->exclusive(function () use ($what): void {
            $this->chimes->session(function (\Closure $chime) use ($what): void {
                $countdown = new Countdown(
                    function (?int $remaining, bool $loud) use ($chime): void {
                        $words = Speech::words($remaining);
                        if (null !== $words) {
                            $this->speech?->say($words);
                        }
                        $chime($loud);
                    },
                    $this->wait,
                    $this->clock,
                );
                try {
                    $what($countdown);
                } finally {
                    $this->speech?->wait();
                }
            });
        });
    }

    private function say(string $line): void
    {
        if (null !== $this->progress) {
            ($this->progress)($line);
        }
    }
}
