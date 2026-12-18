<?php

namespace App\Countdown;

/**
 * No chimes at all, for a countdown that only the editor's overlay shows (via "none").
 */
final class SilentChimes implements Chimes
{
    public function session(\Closure $body): void
    {
        $body(static function (bool $loud): void {
        });
    }

    public function describe(): string
    {
        return 'the editor overlay only';
    }
}
