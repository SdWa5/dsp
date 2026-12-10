<?php

namespace App\Measurement;

use Symfony\Component\Process\Process;

/**
 * The capture of the realtime analyzer: one detached arecord that records into $directory/live.wav for at most
 * MAX_SECONDS and then ends by itself, so a closed browser tab never keeps the interface busy for long. Every
 * frame() reads the newest samples of that file (WavTail) and computes an AnalyzerFrame; the averaging happens
 * in the browser. Every other recording stops the analyzer first (RecorderFactory::create()).
 *
 * State in $directory/state.json: {pid, device, channels, mic, reference, started, seconds}.
 */
class Analyzer
{
    public const MAX_SECONDS = 600;

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Stops a running capture and starts a new one.
     *
     * @return array<string, mixed> the status
     */
    public function start(string $device, int $mic, ?int $reference, int $seconds = self::MAX_SECONDS): array
    {
        if ($mic < 1 || $mic > 32 || (null !== $reference && ($reference < 1 || $reference > 32 || $reference === $mic))) {
            throw new \InvalidArgumentException('Mic and reference are different inputs from 1 to 32.');
        }
        $seconds = max(10, min(self::MAX_SECONDS, $seconds));
        $this->stop();
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $this->directory));
        }
        @unlink($this->wav());
        $channels = max($mic, $reference ?? 0);
        $command = implode(' ', array_map('escapeshellarg', (new Recorder($device, $channels))->command($seconds, $this->wav())));
        $process = Process::fromShellCommandline('setsid '.$command.' > /dev/null 2>&1 < /dev/null & echo $!');
        $process->setTimeout(10);
        $process->run();
        $pid = (int) trim($process->getOutput());
        if ($pid < 1) {
            throw new \RuntimeException(\sprintf('arecord did not start on "%s".', $device));
        }
        file_put_contents($this->statePath(), json_encode([
            'pid' => $pid, 'device' => $device, 'channels' => max(2, $channels), 'mic' => $mic, 'reference' => $reference,
            'started' => time(), 'seconds' => $seconds,
        ], \JSON_THROW_ON_ERROR));

        return $this->status();
    }

    /**
     * Ends the capture, if one runs.
     */
    public function stop(): void
    {
        $state = $this->state();
        if (null !== $state && self::alive($state['pid'])) {
            posix_kill($state['pid'], \SIGTERM);
        }
        @unlink($this->statePath());
    }

    /**
     * {running, device, mic, reference, remaining} of the last capture, running false when none runs.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $state = $this->state();
        $running = null !== $state && self::alive($state['pid']);

        return [
            'running' => $running,
            'device' => $state['device'] ?? null,
            'mic' => $state['mic'] ?? null,
            'reference' => $state['reference'] ?? null,
            'remaining' => $running ? max(0, $state['started'] + $state['seconds'] - time()) : 0,
        ];
    }

    /**
     * The frame of the newest samples, null while nothing was recorded yet.
     *
     * @return array<string, mixed>|null
     */
    public function frame(int $size, string $window, int $perOctave, int $delay): ?array
    {
        $state = $this->state();
        if (null === $state) {
            throw new \RuntimeException('The analyzer is not running.');
        }
        // Before AnalyzerFrame and Fft load, so the JIT compiles their loops
        Jit::enable();
        $channels = null === $state['reference'] ? [$state['mic']] : [$state['mic'], $state['reference']];
        $tail = WavTail::newest($this->wav(), $size, $channels);
        if (null === $tail) {
            return null;
        }
        $frame = AnalyzerFrame::compute(
            $tail['samples'][$state['mic']],
            null === $state['reference'] ? null : ($tail['samples'][$state['reference']] ?? []),
            $size, $window, $perOctave, $delay, $tail['rate'],
        );

        return $frame + ['running' => self::alive($state['pid'])];
    }

    /**
     * The WAV file the capture writes.
     */
    public function wav(): string
    {
        return $this->directory.'/live.wav';
    }

    private function statePath(): string
    {
        return $this->directory.'/state.json';
    }

    /**
     * @return array{pid: int, device: string, channels: int, mic: int, reference: int|null, started: int, seconds: int}|null
     */
    private function state(): ?array
    {
        $json = @file_get_contents($this->statePath());
        $state = false === $json ? null : json_decode($json, true);

        if (!\is_array($state) || !\is_int($state['pid'] ?? null) || !\is_string($state['device'] ?? null) || !\is_int($state['mic'] ?? null)) {
            return null;
        }
        $reference = $state['reference'] ?? null;

        return [
            'pid' => $state['pid'],
            'device' => $state['device'],
            'channels' => \is_int($state['channels'] ?? null) ? $state['channels'] : 2,
            'mic' => $state['mic'],
            'reference' => \is_int($reference) ? $reference : null,
            'started' => \is_int($state['started'] ?? null) ? $state['started'] : 0,
            'seconds' => \is_int($state['seconds'] ?? null) ? $state['seconds'] : 0,
        ];
    }

    private static function alive(int $pid): bool
    {
        // A finished arecord whose zombie nobody reaps still has a /proc entry, so check its state too
        $stat = @file_get_contents('/proc/'.$pid.'/stat');

        return false !== $stat && 1 !== preg_match('/^\d+ \(.*\) Z/', $stat) && str_contains($stat, '(arecord)');
    }
}
