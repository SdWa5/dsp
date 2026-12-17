<?php

namespace App\Measurement;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A flag a command sets from its signal handler, so that Playback stops before the recording and puts the
 * device back instead of the process ending with the tone on.
 */
#[Exclude]
final class Interrupt
{
    private bool $triggered = false;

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

    public function triggered(): bool
    {
        return $this->triggered;
    }
}
