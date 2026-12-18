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
 */
final class CountdownPlayer
{
    private const SLICE = 0.1;

    /** @var \Closure(float): void */
    private readonly \Closure $wait;
    /** @var \Closure(): float */
    private readonly \Closure $clock;
    private bool $started = false;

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
     * The countdown before a take; nothing with a lead of 0. Once it played, the take counts as started, so end()
     * chimes after it; a refused or failed countdown starts nothing.
     */
    public function start(): void
    {
        if (0 !== $this->settings->lead) {
            $this->play(
                \sprintf('Countdown of %d s on %s.', $this->settings->lead, $this->chimes->describe()),
                fn (Countdown $countdown) => $countdown->run($this->settings->lead, $this->settings->gaps),
            );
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
    }

    /**
     * @param \Closure(Countdown): void $what
     */
    private function play(string $line, \Closure $what): void
    {
        if (null !== $this->busy && ($this->busy)()) {
            throw new BridgeException('A recording runs, so the countdown does not play.', 409);
        }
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
