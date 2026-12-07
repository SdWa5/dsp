<?php

namespace App\Tuning;

/**
 * Plays shots and records them. Within one take set every transfer shares one time base, so differences of
 * delay and phase between its shots are meaningful.
 */
interface Rig
{
    /**
     * @param non-empty-list<Shot>          $shots
     * @param (\Closure(string): void)|null $progress gets a line per step
     * @param Live|null                     $live     gets the live spectrum while recording and every analysed shot
     */
    public function take(array $shots, string $name, ?\Closure $progress = null, ?Live $live = null): TakeSet;

    /**
     * @return array<string, mixed>
     */
    public function describe(): array;
}
