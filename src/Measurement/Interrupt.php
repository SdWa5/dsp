<?php

namespace App\Measurement;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A flag a command sets from its signal handler, so that Playback stops before the recording and puts the
 * device back instead of the process ending with the tone on. Watches add other sources, such as the Cancel button
 * of the editor's countdown overlay (CountdownState::takeCancel()); once one of them answers true, the flag stays set.
 */
#[Exclude]
final class Interrupt
{
    private bool $triggered = false;
    /** @var list<\Closure(): bool> */
    private array $watches = [];

    /**
     * The signals a measuring command handles: Ctrl+C, a kill, and SIGHUP of a closed terminal or a dropped ssh -t.
     *
     * @return list<int>
     */
    public static function signals(): array
    {
        return \defined('SIGINT') ? [\SIGINT, \SIGTERM, \SIGHUP] : [];
    }

    public function trigger(): void
    {
        $this->triggered = true;
    }

    /**
     * Asks $requested at every check until the flag is set; true sets it.
     *
     * @param \Closure(): bool $requested
     */
    public function watch(\Closure $requested): void
    {
        $this->watches[] = $requested;
    }

    public function triggered(): bool
    {
        foreach ($this->watches as $requested) {
            if ($this->triggered) {
                break;
            }
            $this->triggered = $requested();
        }

        return $this->triggered;
    }
}
