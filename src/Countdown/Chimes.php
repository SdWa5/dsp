<?php

namespace App\Countdown;

/**
 * Where the chimes of a countdown sound: the PA through the 8x8 (PaChimes) or the board's own output (BoardChimes).
 */
interface Chimes
{
    /**
     * Prepares the output, runs $body with a closure that plays one chime, (bool $loud): void, and puts everything
     * back afterwards, also when $body fails.
     *
     * @param \Closure(\Closure(bool): void): void $body
     */
    public function session(\Closure $body): void;

    /**
     * One line on where the chimes sound, for the console and the editor.
     */
    public function describe(): string;
}
