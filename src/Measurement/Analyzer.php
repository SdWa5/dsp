<?php

namespace App\Measurement;

use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The capture of the realtime analyzer: one detached arecord that records into $directory/live.wav for at most
 * MAX_SECONDS and then ends by itself, so a closed browser tab never keeps the interface busy for long, and one
 * worker (sdwa5-dsp:analyzer-worker, run under nice so it yields to the bridge and the audio) that computes the
 * frames. The worker computes one AnalyzerFrame per interval from the newest samples and writes it to
 * frame.json; a poll only reads that file, so any number of browsers costs one FFT per interval. Every other
 * recording stops the analyzer first (RecorderFactory::create()).
 *
 * Files in $directory: state.json {pid, worker, device, channels, mic, reference, started, seconds}, settings.json
 * {size, window, per_octave, delay, interval} as the last poll asked, frame.json the newest frame with its seq and
 * settings.
 */
class Analyzer
{
    public const MAX_SECONDS = 600;
    public const NICE = 10;
    public const INTERVALS = [0.25, 5.0];

    /**
     * @param string|null $console bin/console that runs the worker, null to compute nothing in the background (tests)
     */
    public function __construct(private readonly string $directory, private readonly ?string $console = null)
    {
    }

    /**
     * Stops a running capture and starts a new one with its worker.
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
        @unlink($this->path('frame.json'));
        $channels = max($mic, $reference ?? 0);
        $pid = self::detach((new Recorder($device, $channels))->command($seconds, $this->wav()));
        if (null === $pid) {
            throw new \RuntimeException(\sprintf('arecord did not start on "%s".', $device));
        }
        self::write($this->path('state.json'), [
            'pid' => $pid, 'worker' => null, 'device' => $device, 'channels' => max(2, $channels), 'mic' => $mic,
            'reference' => $reference, 'started' => time(), 'seconds' => $seconds,
        ]);
        if (null !== $this->console && '' !== $this->console) {
            $php = (new PhpExecutableFinder())->find(false);
            // php-fpm is no CLI; the finder falls back to the php on the PATH
            $worker = false === $php ? null : self::detach(['nice', '-n', (string) self::NICE, $php, $this->console, 'sdwa5-dsp:analyzer-worker']);
            $state = $this->state();
            if (null !== $state) {
                self::write($this->path('state.json'), ['worker' => $worker] + $state);
            }
        }

        return $this->status();
    }

    /**
     * Ends the capture and its worker, if they run.
     */
    public function stop(): void
    {
        $state = $this->state();
        if (null !== $state) {
            if (self::alive($state['pid'], 'arecord')) {
                posix_kill($state['pid'], \SIGTERM);
            }
            if (null !== $state['worker'] && self::alive($state['worker'], 'php')) {
                posix_kill($state['worker'], \SIGTERM);
            }
        }
        @unlink($this->path('state.json'));
    }

    /**
     * {running, device, mic, reference, remaining} of the last capture, running false when none runs.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $state = $this->state();
        $running = null !== $state && self::alive($state['pid'], 'arecord');

        return [
            'running' => $running,
            'device' => $state['device'] ?? null,
            'mic' => $state['mic'] ?? null,
            'reference' => $state['reference'] ?? null,
            'remaining' => $running ? max(0, $state['started'] + $state['seconds'] - time()) : 0,
        ];
    }

    /**
     * Asks the worker for these settings and returns the newest frame it wrote, null before its first. The frame
     * carries the settings it was computed with, which lag one interval behind a change.
     *
     * @return array<string, mixed>|null
     */
    public function frame(int $size, string $window, int $perOctave, int $delay, float $interval = 0.5): ?array
    {
        if (null === $this->state()) {
            throw new \RuntimeException('The analyzer is not running.');
        }
        $settings = self::settings(['size' => $size, 'window' => $window, 'per_octave' => $perOctave, 'delay' => $delay, 'interval' => $interval]);
        if ($settings !== $this->readJson('settings.json')) {
            self::write($this->path('settings.json'), $settings);
        }
        $frame = $this->readJson('frame.json');

        return null === $frame ? null : ['running' => $this->status()['running']] + $frame;
    }

    /**
     * One worker step: the frame of the newest samples with the asked settings, written to frame.json. False when
     * the capture is gone and the worker should end; null when there are no samples yet.
     *
     * @return array<string, mixed>|false|null
     */
    public function step(int $seq = 1): array|false|null
    {
        $state = $this->state();
        if (null === $state) {
            return false;
        }
        $settings = self::settings($this->readJson('settings.json') ?? []);
        $channels = null === $state['reference'] ? [$state['mic']] : [$state['mic'], $state['reference']];
        $tail = WavTail::newest($this->wav(), $settings['size'], $channels);
        if (null === $tail) {
            return null;
        }
        $started = hrtime(true);
        $frame = AnalyzerFrame::compute(
            $tail['samples'][$state['mic']],
            null === $state['reference'] ? null : ($tail['samples'][$state['reference']] ?? []),
            $settings['size'], $settings['window'], $settings['per_octave'], $settings['delay'], $tail['rate'],
        );
        $frame += ['seq' => $seq, 'settings' => $settings, 'compute_ms' => round((hrtime(true) - $started) / 1e6, 1)];
        self::write($this->path('frame.json'), $frame);

        return $frame;
    }

    /**
     * The worker loop: a step every interval until the capture ends or is stopped.
     */
    public function run(?\Closure $sleep = null): void
    {
        $sleep ??= static fn (float $seconds) => usleep((int) ($seconds * 1e6));
        for ($seq = 1;; ++$seq) {
            $began = microtime(true);
            $frame = $this->step($seq);
            $state = $this->state();
            if (false === $frame || null === $state || (null !== $frame && !self::alive($state['pid'], 'arecord'))) {
                return;
            }
            if (time() > $state['started'] + $state['seconds'] + 5) {
                return;
            }
            $interval = self::settings($this->readJson('settings.json') ?? [])['interval'];
            $sleep(max(0.05, $interval - (microtime(true) - $began)));
        }
    }

    /**
     * The WAV file the capture writes.
     */
    public function wav(): string
    {
        return $this->path('live.wav');
    }

    /**
     * Settings with defaults, checked; throws InvalidArgumentException on a bad value.
     *
     * @param array<mixed> $values
     *
     * @return array{size: int, window: string, per_octave: int, delay: int, interval: float}
     */
    public static function settings(array $values): array
    {
        $settings = [
            'size' => \is_int($values['size'] ?? null) ? $values['size'] : 8192,
            'window' => \is_string($values['window'] ?? null) ? $values['window'] : 'hann',
            'per_octave' => \is_int($values['per_octave'] ?? null) ? $values['per_octave'] : 12,
            'delay' => \is_int($values['delay'] ?? null) ? $values['delay'] : 0,
            'interval' => is_numeric($values['interval'] ?? null) ? (float) $values['interval'] : 0.5,
        ];
        if (!\in_array($settings['size'], AnalyzerFrame::SIZES, true)) {
            throw new \InvalidArgumentException(\sprintf('The FFT size must be one of %s.', implode(', ', AnalyzerFrame::SIZES)));
        }
        if (!\in_array($settings['window'], AnalyzerFrame::WINDOWS, true)) {
            throw new \InvalidArgumentException(\sprintf('The window must be one of %s.', implode(', ', AnalyzerFrame::WINDOWS)));
        }
        if (!\in_array($settings['per_octave'], AnalyzerFrame::RESOLUTIONS, true)) {
            throw new \InvalidArgumentException(\sprintf('The band resolution must be one of %s per octave.', implode(', ', AnalyzerFrame::RESOLUTIONS)));
        }
        if (abs($settings['delay']) >= $settings['size'] >> 1) {
            throw new \InvalidArgumentException('The delay must be below half the FFT size.');
        }
        $settings['interval'] = max(self::INTERVALS[0], min(self::INTERVALS[1], $settings['interval']));

        return $settings;
    }

    private function path(string $name): string
    {
        return $this->directory.'/'.$name;
    }

    /**
     * @return array<mixed>|null
     */
    private function readJson(string $name): ?array
    {
        $json = @file_get_contents($this->path($name));
        $data = false === $json ? null : json_decode($json, true);

        return \is_array($data) ? $data : null;
    }

    /**
     * Writes through a temporary file and a rename, so a reader never sees half a file.
     *
     * @param array<mixed> $data
     */
    private static function write(string $path, array $data): void
    {
        $temporary = $path.'.'.getmypid().'.tmp';
        file_put_contents($temporary, json_encode($data, \JSON_THROW_ON_ERROR));
        rename($temporary, $path);
    }

    /**
     * Starts a command in its own session, detached from this request, and returns its pid.
     *
     * @param list<string> $command
     */
    private static function detach(array $command): ?int
    {
        $line = implode(' ', array_map('escapeshellarg', $command));
        $process = Process::fromShellCommandline('setsid '.$line.' > /dev/null 2>&1 < /dev/null & echo $!');
        $process->setTimeout(10);
        $process->run();
        $pid = (int) trim($process->getOutput());

        return $pid > 0 ? $pid : null;
    }

    /**
     * @return array{pid: int, worker: int|null, device: string, channels: int, mic: int, reference: int|null, started: int, seconds: int}|null
     */
    private function state(): ?array
    {
        $state = $this->readJson('state.json');
        if (null === $state || !\is_int($state['pid'] ?? null) || !\is_string($state['device'] ?? null) || !\is_int($state['mic'] ?? null)) {
            return null;
        }
        $reference = $state['reference'] ?? null;
        $worker = $state['worker'] ?? null;

        return [
            'pid' => $state['pid'],
            'worker' => \is_int($worker) ? $worker : null,
            'device' => $state['device'],
            'channels' => \is_int($state['channels'] ?? null) ? $state['channels'] : 2,
            'mic' => $state['mic'],
            'reference' => \is_int($reference) ? $reference : null,
            'started' => \is_int($state['started'] ?? null) ? $state['started'] : 0,
            'seconds' => \is_int($state['seconds'] ?? null) ? $state['seconds'] : 0,
        ];
    }

    /**
     * Whether $pid runs and is the named program; a zombie or a reused pid does not count.
     */
    private static function alive(int $pid, string $program): bool
    {
        $stat = @file_get_contents('/proc/'.$pid.'/stat');

        return false !== $stat && 1 !== preg_match('/^\d+ \(.*\) Z/', $stat) && str_contains($stat, '('.$program);
    }
}
