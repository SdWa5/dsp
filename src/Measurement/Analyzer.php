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
 * recording hands over the interface when it starts (RecorderFactory::create() → follow()): the analyzer's own
 * arecord ends and the worker reads the take's WAV file until it stays unchanged for FOLLOW_IDLE seconds. The
 * own capture does not resume by itself; the owner presses Start again. A followed take with a <name>.play.wav
 * beside it (a laptop-rig take, whose card has no loopback) uses that played signal as the reference.
 *
 * The removed delay works as a delay line: the reference window is read that many frames earlier than the mic
 * window. Every DelaySearch::EVERY-th frame searches the delay over DelaySearch's own, longer windows; the frames
 * between show the last result of the same take and reference.
 *
 * Files in $directory: state.json {pid, worker, device, channels, mic, reference, started, seconds, source}, settings.json
 * {size, window, per_octave, delay, interval} as the last poll asked, frame.json the newest frame with its seq and
 * settings.
 */
class Analyzer
{
    public const MAX_SECONDS = 600;
    public const NICE = 10;
    public const INTERVALS = [0.25, 5.0];
    public const FOLLOW_IDLE = 10;
    // Linux signal numbers; the named signal constants come from pcntl, which PHP-FPM does not load
    private const TERM = 15;
    private const KILL = 9;

    /** @var array{origin: string, delay: int, polarity: int}|null the last delay search of this worker */
    private ?array $search = null;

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
            'reference' => $reference, 'started' => time(), 'seconds' => $seconds, 'source' => null,
        ]);
        $this->spawnWorker();

        return $this->status();
    }

    /**
     * Hands the interface to a take that starts recording into $wav: the own arecord ends (SIGKILL after one
     * second) and the worker reads $wav instead. Nothing happens while no analyzer runs. Throws when the own
     * arecord cannot be stopped, so the take fails with that reason instead of a busy device.
     */
    public function follow(string $wav): void
    {
        $state = $this->state();
        if (null === $state) {
            return;
        }
        // The source first: a worker step that sees the own arecord gone must already find the take
        $source = str_starts_with($wav, '/') ? $wav : getcwd().'/'.$wav;
        @unlink($this->path('frame.json'));
        self::write($this->path('state.json'), ['source' => $source, 'followed' => time()] + $state);
        self::endCapture($state['pid']);
        if (null === $state['worker'] || !self::alive($state['worker'], 'php')) {
            $this->spawnWorker();
        }
    }

    /**
     * Ends the capture and its worker, if they run.
     */
    public function stop(): void
    {
        $state = $this->state();
        if (null !== $state) {
            // Waits, so a start right after finds the interface free
            self::endCapture($state['pid']);
            if (null !== $state['worker'] && self::alive($state['worker'], 'php')) {
                posix_kill($state['worker'], self::TERM);
            }
        }
        @unlink($this->path('state.json'));
    }

    /**
     * {running, following, ended, device, mic, reference, remaining} of the last capture, running false when none
     * runs. following: a take's WAV is read; ended: that take stopped writing it.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $state = $this->state();
        $following = null !== $state && null !== $state['source'] && !$this->idle($state['source'], $state['followed']);
        $capturing = null !== $state && null === $state['source'] && self::alive($state['pid'], 'arecord');
        $running = $following || $capturing;

        return [
            'running' => $running,
            'following' => $following,
            'ended' => null !== $state && null !== $state['source'] && !$following,
            'device' => $state['device'] ?? null,
            'mic' => $state['mic'] ?? null,
            'reference' => $state['reference'] ?? null,
            'remaining' => $capturing ? max(0, $state['started'] + $state['seconds'] - time()) : 0,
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
        $status = $this->status();

        return null === $frame ? null : ['running' => $status['running'], 'following' => $status['following'], 'ended' => $status['ended']] + $frame;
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
        $play = null !== $state['source'] && str_ends_with($state['source'], '.wav') ? substr($state['source'], 0, -4).'.play.wav' : null;
        $play = null !== $play && is_file($play) ? $play : null;
        $channels = null !== $play || null === $state['reference'] ? [$state['mic']] : [$state['mic'], $state['reference']];
        $file = $state['source'] ?? $this->wav();
        $started = hrtime(true);
        try {
            $tail = WavTail::newest($file, $settings['size'], $channels);
            if (null === $tail) {
                return null;
            }
            $mic = $tail['samples'][$state['mic']];
            $end = $tail['end'];
            // The reference: the take's played signal (aplay's start offset is part of the delay) or its input
            $refFile = $play ?? $file;
            $refChannels = null === $play && null !== $state['reference'] ? [$state['reference']] : null;
            $source = null !== $play ? 'played' : (null === $state['reference'] ? null : 'input');
            $reference = null;
            if (null !== $source) {
                // Delay line: the reference window ends the removed delay earlier than the mic window
                $read = WavTail::range($refFile, $end - \count($mic) - $settings['delay'], \count($mic), $refChannels);
                $reference = null !== $read && $read['rate'] === $tail['rate'] ? $read['samples'] : null;
            }
            $origin = $state['source'].'|'.$source;
            if (null !== $source && 1 === $seq % DelaySearch::EVERY) {
                $searchMic = WavTail::range($file, $end - DelaySearch::SPAN, DelaySearch::SPAN, [$state['mic']]);
                $searchRef = WavTail::range($refFile, $end - DelaySearch::SPAN - DelaySearch::RANGE, DelaySearch::SPAN + DelaySearch::RANGE, $refChannels);
                $found = null !== $searchMic && null !== $searchRef && $searchRef['rate'] === $tail['rate'] ? DelaySearch::find($searchMic['samples'], $searchRef['samples']) : null;
                $this->search = null === $found ? null : ['origin' => $origin] + $found;
            }
        } catch (\InvalidArgumentException) {
            $missing = null !== $state['reference'] && $state['reference'] > $state['mic'] ? $state['reference'] : $state['mic'];
            $frame = ['error' => \sprintf('This take records no input %d.', $missing), 'seq' => $seq, 'settings' => $settings];
            self::write($this->path('frame.json'), $frame);

            return $frame;
        }
        $search = null !== $this->search && $origin === $this->search['origin'] ? $this->search : null;
        $frame = AnalyzerFrame::compute($mic, $reference, $settings['size'], $settings['window'], $settings['per_octave'], $tail['rate']);
        $frame += [
            'delay' => $search['delay'] ?? null,
            'polarity' => $search['polarity'] ?? null,
            'seq' => $seq,
            'settings' => $settings,
            'source' => $state['source'],
            'reference_source' => $source,
            'compute_ms' => round((hrtime(true) - $started) / 1e6, 1),
        ];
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
            if (false === $frame || null === $state) {
                return;
            }
            if (null !== $state['source']) {
                // A take may outlast the own capture window; it ends when its file stops growing
                if ($this->idle($state['source'], $state['followed'])) {
                    return;
                }
            } elseif ((null !== $frame && !self::alive($state['pid'], 'arecord')) || time() > $state['started'] + $state['seconds'] + 5) {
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
        if ($settings['delay'] < 0 || $settings['delay'] > DelaySearch::RANGE) {
            throw new \InvalidArgumentException(\sprintf('The delay must be between 0 and %d samples.', DelaySearch::RANGE));
        }
        $settings['interval'] = max(self::INTERVALS[0], min(self::INTERVALS[1], $settings['interval']));

        return $settings;
    }

    /**
     * Starts the niced worker and records its pid in the state; nothing without a console (tests).
     */
    private function spawnWorker(): void
    {
        if (null === $this->console || '' === $this->console) {
            return;
        }
        $php = (new PhpExecutableFinder())->find(false);
        // php-fpm is no CLI; the finder falls back to the php on the PATH
        $worker = false === $php ? null : self::detach(['nice', '-n', (string) self::NICE, $php, $this->console, 'sdwa5-dsp:analyzer-worker']);
        $state = $this->state();
        if (null !== $state) {
            self::write($this->path('state.json'), ['worker' => $worker] + $state);
        }
    }

    /**
     * Ends an arecord of the analyzer and waits until it is gone: TERM, up to one second, then KILL. Throws when
     * it still runs, so the caller fails with that reason instead of a busy device.
     */
    private static function endCapture(int $pid): void
    {
        if (!self::alive($pid, 'arecord')) {
            return;
        }
        posix_kill($pid, self::TERM);
        for ($wait = 0; $wait < 50 && self::alive($pid, 'arecord'); ++$wait) {
            usleep(20000);
        }
        if (self::alive($pid, 'arecord')) {
            posix_kill($pid, self::KILL);
            usleep(50000);
        }
        if (self::alive($pid, 'arecord')) {
            throw new \RuntimeException('The realtime analyzer capture did not stop.');
        }
    }

    /**
     * Whether a followed take's file is unchanged, or still or again missing, for FOLLOW_IDLE seconds since the
     * hand-over.
     */
    private function idle(string $source, int $followed): bool
    {
        clearstatcache(true, $source);
        $changed = @filemtime($source);

        return time() - max(false === $changed ? 0 : $changed, $followed) > self::FOLLOW_IDLE;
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
     * @return array{pid: int, worker: int|null, device: string, channels: int, mic: int, reference: int|null, started: int, seconds: int, source: string|null, followed: int}|null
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
            'source' => \is_string($state['source'] ?? null) ? $state['source'] : null,
            'followed' => \is_int($state['followed'] ?? null) ? $state['followed'] : 0,
        ];
    }

    /**
     * Whether $pid runs and is the named program; a zombie or a reused pid does not count.
     *
     * @phpstan-impure
     */
    private static function alive(int $pid, string $program): bool
    {
        $stat = @file_get_contents('/proc/'.$pid.'/stat');

        return false !== $stat && 1 !== preg_match('/^\d+ \(.*\) Z/', $stat) && str_contains($stat, '('.$program);
    }
}
