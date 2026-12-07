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
 */
final class Live
{
    private int $seq;
    private float $last = 0.0;
    private string $wav = '';
    private ?LiveSpectrum $mic = null;
    private ?LiveSpectrum $reference = null;

    public function __construct(
        private readonly string $path,
        private readonly float $interval = 0.5,
    ) {
        $this->seq = self::read($path, 0)['seq'];
    }

    /**
     * Starts the events of a new take; the events of the previous one are dropped.
     */
    public function begin(string $step, int $shots): void
    {
        $dir = \dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $dir));
        }
        file_put_contents($this->path, '', \LOCK_EX);
        $this->wav = '';
        $this->emit(['phase' => 'start', 'step' => $step, 'shots' => $shots]);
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

    public function end(?string $error = null): void
    {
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
        $line = json_encode(['seq' => ++$this->seq, 'time' => round(microtime(true), 3)] + $event, \JSON_THROW_ON_ERROR);
        file_put_contents($this->path, $line."\n", \FILE_APPEND | \LOCK_EX);
    }
}
