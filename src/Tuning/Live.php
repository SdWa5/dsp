<?php

namespace App\Tuning;

use App\Measurement\Levels;
use App\Measurement\LiveSpectrum;
use App\Measurement\Transfer;
use App\Measurement\WavTail;

/**
 * Progress of the running take as numbered events in an NDJSON file, which the browser polls through
 * /api/tuning/live while the take request blocks. The numbers keep counting across takes, so a page that polls
 * with the last number it saw never misses or repeats an event.
 *
 * Events: start {step, shots}; record {shot, k, elapsed, total, rms, spectrum: {freqs, mic, ref}} about every
 * $interval seconds; shot {shot, k, response: {freqs, db, coherence}} after each analysis; done; error {message}.
 *
 * A take's events start with its first measured event: begin() only notes the start event, and the first event
 * after it drops the events of the previous take. A take that fails before it measured, e.g. refused by the
 * measurement lock of a running one in another tab, writes nothing and leaves the running take's events alone; its
 * HTTP answer or the CLI reports the error.
 */
final class Live
{
    private int $seq;
    private float $last = 0.0;
    private string $wav = '';
    private ?LiveSpectrum $mic = null;
    private ?LiveSpectrum $reference = null;
    /** @var array{phase: 'start', step: string, shots: int}|null the start event until the take's first event */
    private ?array $pending = null;

    public function __construct(
        private readonly string $path,
        private readonly float $interval = 0.5,
    ) {
        $this->seq = self::read($path, 0)['seq'];
    }

    /**
     * Notes the start of a new take, written with its first event.
     */
    public function begin(string $step, int $shots): void
    {
        $this->pending = ['phase' => 'start', 'step' => $step, 'shots' => $shots];
        $this->wav = '';
    }

    /**
     * Called often while $wav records: at most every $interval seconds it reads the newest samples of the mic
     * and the reference input and adds a record event.
     */
    public function tick(string $wav, int $mic, ?int $reference, string $shot, int $k, float $elapsed, float $total): void
    {
        $now = microtime(true);
        if ($now - $this->last < $this->interval) {
            return;
        }
        $this->last = $now;
        if ($wav !== $this->wav) {
            $this->wav = $wav;
            $this->mic = new LiveSpectrum();
            $this->reference = null === $reference ? null : new LiveSpectrum();
        }
        $tail = WavTail::newest($wav, LiveSpectrum::SIZE, null === $reference ? [$mic] : [$mic, $reference]);
        if (null === $tail || null === $this->mic) {
            return;
        }
        $this->mic->update($tail['samples'][$mic]);
        $this->reference?->update($tail['samples'][$reference] ?? []);
        $this->emit([
            'phase' => 'record', 'shot' => $shot, 'k' => $k, 'elapsed' => round($elapsed, 2), 'total' => round($total, 2),
            'rms' => round(Levels::of($tail['samples'][$mic])->rms, 1),
            'spectrum' => ['freqs' => $this->mic->freqs, 'mic' => $this->mic->db(), 'ref' => $this->reference?->db()],
        ]);
    }

    /**
     * The analysed transfer of one shot on 1/12-octave points.
     */
    public function shot(string $shot, int $k, Transfer $transfer): void
    {
        $points = $transfer->points(12);
        $this->emit(['phase' => 'shot', 'shot' => $shot, 'k' => $k, 'response' => [
            'freqs' => array_map(static fn (array $p): float => round($p[0], 1), $points),
            'db' => array_map(static fn (array $p): float => round($p[1], 2), $points),
            'coherence' => array_map(static fn (array $p): float => round($p[3], 3), $points),
        ]]);
    }

    /**
     * Ends the take with done or error. A take that wrote no event yet never measured and writes nothing.
     */
    public function end(?string $error = null): void
    {
        if (null !== $this->pending) {
            $this->pending = null;

            return;
        }
        $this->emit(null === $error ? ['phase' => 'done'] : ['phase' => 'error', 'message' => $error]);
    }

    /**
     * The events after number $since, and the last number in the file, or $since when it is empty.
     *
     * @return array{seq: int, events: list<array<string, mixed>>}
     */
    public static function read(string $path, int $since): array
    {
        $lines = is_file($path) ? @file($path, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) : false;
        $events = [];
        $seq = $since;
        foreach (false === $lines ? [] : $lines as $line) {
            $event = json_decode($line, true);
            if (!\is_array($event) || !\is_int($event['seq'] ?? null)) {
                continue;
            }
            $seq = max($seq, $event['seq']);
            if ($event['seq'] > $since) {
                $events[] = $event;
            }
        }

        return ['seq' => $seq, 'events' => $events];
    }

    /**
     * @param array<string, mixed> $event
     */
    private function emit(array $event): void
    {
        if (null !== $this->pending) {
            $dir = \dirname($this->path);
            if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
                throw new \RuntimeException(\sprintf('Cannot create "%s".', $dir));
            }
            // Count on from the newest event, which another take may have written since this instance was made
            $this->seq = self::read($this->path, 0)['seq'];
            file_put_contents($this->path, $this->line($this->pending), \LOCK_EX);
            $this->pending = null;
        }
        file_put_contents($this->path, $this->line($event), \FILE_APPEND | \LOCK_EX);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function line(array $event): string
    {
        return json_encode(['seq' => ++$this->seq, 'time' => round(microtime(true), 3)] + $event, \JSON_THROW_ON_ERROR)."\n";
    }
}
