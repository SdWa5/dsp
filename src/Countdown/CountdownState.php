<?php

namespace App\Countdown;

/**
 * What the countdown before a take is doing right now, shared between the process that plays it (a command or an
 * editor request) and every open editor page, which reads it through GET /api/measuring and shows the overlay.
 *
 * A run goes through three phases in state.json of the countdown directory: "countdown" until the take starts,
 * "measuring" while it records, with its end when the caller knows the length, and "done" for DONE seconds, with
 * "cancelled" when the overlay's Cancel button or a signal stopped it. The editor's Cancel writes the run's id to the
 * cancel file; the measuring process watches it through its Interrupt (takeCancel()), so the countdown stops before
 * the take plays and a running take stops the way Ctrl+C stops it, putting the device back.
 *
 * A state whose process is gone, or that outlived its expected end by GRACE seconds, counts as no state, so a killed
 * process never leaves the overlay up. A detached run (sdwa5-dsp:countdown start, whose takes run in further
 * processes) has no process to check and ends with sdwa5-dsp:countdown end, or after DETACHED seconds.
 */
final class CountdownState
{
    /** Seconds the overlay shows the end of a run */
    public const DONE = 4.0;
    /** Seconds past the expected end of a phase before the state counts as stale */
    public const GRACE = 60.0;
    /** Seconds a detached take series, or a take of unknown length, may record before the state counts as stale */
    public const DETACHED = 1800.0;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): float)|null $clock seconds since the epoch, shared by every process
     */
    public function __construct(
        private readonly string $directory,
        ?\Closure $clock = null,
        private readonly string $proc = '/proc',
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function file(): string
    {
        return $this->directory.'/state.json';
    }

    public function cancelFile(): string
    {
        return $this->directory.'/cancel';
    }

    /**
     * Starts a run: the countdown of $lead seconds before the take $name. Answers the run's id.
     *
     * @param array{visual: bool, size: string, vibrate: bool} $visual   how the overlay shows it
     * @param bool                                             $detached the takes run in other processes
     */
    public function begin(string $name, int $lead, array $visual, bool $detached = false): string
    {
        @unlink($this->cancelFile());
        $id = bin2hex(random_bytes(8));
        $now = ($this->clock)();
        $this->write([
            'id' => $id, 'name' => $name, 'phase' => 'countdown', 'lead' => $lead, 'started' => $now, 'ends' => $now + $lead,
            'until' => null, 'cancelled' => false, 'cancelling' => false, 'pid' => $detached ? null : getmypid(), ...$visual,
        ]);

        return $id;
    }

    /**
     * The take of run $id records now, for $seconds when known.
     */
    public function measuring(string $id, ?float $seconds): void
    {
        $this->update($id, function (array $state) use ($seconds): array {
            $now = ($this->clock)();

            return ['phase' => 'measuring', 'since' => $now, 'until' => null === $seconds ? null : $now + $seconds] + $state;
        });
    }

    /**
     * Run $id is over, or with $id null whichever run is active (sdwa5-dsp:countdown end).
     */
    public function finish(?string $id, bool $cancelled = false): void
    {
        $id ??= $this->active()['id'] ?? null;
        if (null !== $id) {
            $this->update($id, fn (array $state): array => ['phase' => 'done', 'at' => ($this->clock)(), 'cancelled' => $cancelled || $state['cancelling']] + $state);
        }
    }

    /**
     * Forgets run $id at once, for a countdown that failed before its take.
     */
    public function drop(string $id): void
    {
        if ($id === ($this->read()['id'] ?? null)) {
            @unlink($this->file());
        }
    }

    /**
     * The Cancel button: asks the process of run $id to stop. False when that run is no longer active.
     *
     * @phpstan-impure
     */
    public function cancel(string $id): bool
    {
        if ($id !== ($this->active()['id'] ?? null)) {
            return false;
        }
        if (false === @file_put_contents($this->cancelFile(), $id)) {
            throw new \RuntimeException(\sprintf('Cannot write %s.', $this->cancelFile()));
        }
        $this->update($id, static fn (array $state): array => ['cancelling' => true] + $state);

        return true;
    }

    /**
     * Whether the active run was cancelled, for Interrupt::watch(): the first process that asks ends the run and
     * answers true, so a cancel never reaches the next run.
     *
     * @phpstan-impure
     */
    public function takeCancel(): bool
    {
        if (!is_file($this->cancelFile())) {
            return false;
        }
        $id = trim((string) @file_get_contents($this->cancelFile()));
        if ('' === $id || $id !== ($this->active()['id'] ?? null)) {
            return false;
        }
        @unlink($this->cancelFile());
        $this->finish($id, true);

        return true;
    }

    /**
     * The run the overlay shows, null when none: id, name, phase (countdown, measuring or done), remaining (seconds
     * until the take starts, or until it ends while measuring, null when unknown), lead, cancelled, cancelling, and
     * the overlay settings visual, size and vibrate.
     *
     * @return array{id: string, name: string, phase: string, remaining: float|null, lead: int, cancelled: bool, cancelling: bool, visual: bool, size: string, vibrate: bool}|null
     *
     * @phpstan-impure it follows the clock and the file
     */
    public function current(): ?array
    {
        $state = $this->read();
        if (null === $state || $this->stale($state)) {
            return null;
        }
        $now = ($this->clock)();
        $remaining = match ($state['phase']) {
            'countdown' => max(0.0, $state['ends'] - $now),
            'measuring' => null === $state['until'] ? null : max(0.0, $state['until'] - $now),
            default => null,
        };

        return [
            'id' => $state['id'], 'name' => $state['name'], 'phase' => $state['phase'], 'remaining' => null === $remaining ? null : round($remaining, 2),
            'lead' => $state['lead'], 'cancelled' => $state['cancelled'], 'cancelling' => $state['cancelling'],
            'visual' => $state['visual'], 'size' => $state['size'], 'vibrate' => $state['vibrate'],
        ];
    }

    /**
     * The state while its run counts down or records, else null.
     *
     * @return array<string, mixed>|null
     */
    private function active(): ?array
    {
        $state = $this->read();

        return null !== $state && 'done' !== $state['phase'] && !$this->stale($state) ? $state : null;
    }

    /**
     * @param array{phase: string, pid: int|null, ends: float, until: float|null, since: float|null, started: float, at: float|null} $state
     */
    private function stale(array $state): bool
    {
        $now = ($this->clock)();
        if ('done' === $state['phase']) {
            return $now > ($state['at'] ?? 0.0) + self::DONE;
        }
        if (\is_int($state['pid']) && !is_dir($this->proc.'/'.$state['pid'])) {
            return true;
        }
        $end = match (true) {
            'countdown' === $state['phase'] => $state['ends'] + self::GRACE,
            null !== $state['until'] => $state['until'] + self::GRACE,
            default => ($state['since'] ?? $state['started']) + self::DETACHED,
        };

        return $now > $end;
    }

    /**
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    private function update(string $id, \Closure $change): void
    {
        $state = $this->read();
        if (null !== $state && $id === $state['id'] && 'done' !== $state['phase']) {
            $this->write($change($state));
        }
    }

    /**
     * The stored state with every value checked, null without a readable one.
     *
     * @return array{id: string, name: string, phase: string, lead: int, started: float, ends: float, until: float|null, since: float|null, at: float|null, cancelled: bool, cancelling: bool, pid: int|null, visual: bool, size: string, vibrate: bool}|null
     */
    private function read(): ?array
    {
        $json = @file_get_contents($this->file());
        $state = false === $json ? null : json_decode($json, true);
        if (!\is_array($state) || !\is_string($state['id'] ?? null) || !\in_array($state['phase'] ?? null, ['countdown', 'measuring', 'done'], true)) {
            return null;
        }
        $number = static fn (mixed $value): ?float => \is_int($value) || \is_float($value) ? (float) $value : null;

        return [
            'id' => $state['id'], 'name' => \is_string($state['name'] ?? null) ? $state['name'] : '', 'phase' => $state['phase'],
            'lead' => \is_int($state['lead'] ?? null) ? $state['lead'] : 0, 'started' => $number($state['started'] ?? null) ?? 0.0,
            'ends' => $number($state['ends'] ?? null) ?? 0.0, 'until' => $number($state['until'] ?? null),
            'since' => $number($state['since'] ?? null), 'at' => $number($state['at'] ?? null),
            'cancelled' => true === ($state['cancelled'] ?? null), 'cancelling' => true === ($state['cancelling'] ?? null),
            'pid' => \is_int($state['pid'] ?? null) ? $state['pid'] : null, 'visual' => false !== ($state['visual'] ?? null),
            'size' => \is_string($state['size'] ?? null) ? $state['size'] : 'normal', 'vibrate' => true === ($state['vibrate'] ?? null),
        ];
    }

    /**
     * Through a temporary file and a rename, so a reader never sees half a state.
     *
     * @param array<string, mixed> $state
     */
    private function write(array $state): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $this->directory));
        }
        $temporary = $this->file().'.'.getmypid().'.tmp';
        if (false === @file_put_contents($temporary, json_encode($state, \JSON_THROW_ON_ERROR)) || !@rename($temporary, $this->file())) {
            @unlink($temporary);

            throw new \RuntimeException(\sprintf('Cannot save the countdown state to %s.', $this->file()));
        }
    }
}
