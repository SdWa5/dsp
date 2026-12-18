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
 * "Follow measurements" (follow.json, kept across stop()) goes further: an idle analyzer starts with any take, the
 * analyzer shows the take's device, mic and reference, lists every take since, shows the newest unless one is
 * selected, and once no measurement lock (Playback::lockPath(), probed in /proc/locks, never taken) has been held
 * and the newest take has not grown for SHOT_GAP seconds it restarts its own capture, or ends when it had none.
 * SHOT_GAP lies above the free time between the shots of one run (1 s on the laptop rig, measured; analysis and
 * settle on the device rig, estimated at 3 s).
 *
 * One capture holds every chosen mic input and the reference; each frame carries one entry per mic (mics), and the
 * browser draws them and their average. The removed delay works as a delay line per mic: the reference window is
 * read that many frames earlier than that mic's window, and mics with the same delay share one reference FFT.
 * Every DelaySearch::EVERY-th frame searches the delay of the next mic in turn over DelaySearch's own, longer
 * windows, so the search costs the same for any number of mics; the frames between show each mic's last result of
 * the same take and reference.
 *
 * Files in $directory: state.json {pid, worker, device, channels, mics, reference, started, seconds, source,
 * followed, own, takes, selected} with the effective inputs (a single mic of before 1.69.0 still reads), own the
 * settings of Start, follow.json {on}, settings.json {size, window, per_octave, delay, delays, interval} as the last
 * poll asked, frame.json the newest frame with its seq and settings.
 */
class Analyzer
{
    public const MAX_SECONDS = 600;
    public const NICE = 10;
    public const INTERVALS = [0.25, 5.0];
    public const FOLLOW_IDLE = 10;
    public const SHOT_GAP = 5;
    public const TAKES = 8;
    /** Mic inputs of one capture at most: each costs one FFT per frame on the board. */
    public const MICS = 8;
    // Linux signal numbers; the named signal constants come from pcntl, which PHP-FPM does not load
    private const TERM = 15;
    private const KILL = 9;

    /** @var array{origin: string, found: array<int, array{delay: int, polarity: int}>}|null the last delay search per mic input of this worker */
    private ?array $search = null;

    /**
     * @param string|null $console    bin/console that runs the worker, null to compute nothing in the background (tests)
     * @param string|null $socket     the bridge socket, whose directory holds the measurement locks; null probes none
     * @param string|null $workerCpus CPU list for taskset -c that the worker is pinned to, e.g. 2-4 for three of the
     *                                VIM3's big cores (docs/vim3.md); null or empty leaves it to the scheduler
     */
    public function __construct(private readonly string $directory, private readonly ?string $console = null, private readonly ?string $socket = null, private readonly ?string $workerCpus = null)
    {
    }

    /**
     * Stops a running capture and starts a new one with its worker. One arecord records every mic and the reference.
     *
     * @param list<int> $mics the mic inputs, 1 to MICS of them
     *
     * @return array<string, mixed> the status
     */
    public function start(string $device, array $mics, ?int $reference, int $seconds = self::MAX_SECONDS): array
    {
        $inputs = [...$mics, ...(null === $reference ? [] : [$reference])];
        $valid = array_filter($inputs, static fn (int $input): bool => $input >= 1 && $input <= 32);
        if ([] === $mics || \count($mics) > self::MICS || \count($valid) !== \count($inputs) || \count(array_unique($inputs)) !== \count($inputs)) {
            throw new \InvalidArgumentException(\sprintf('Mics and reference are 1 to %d different inputs from 1 to 32, the reference none of the mics.', self::MICS));
        }
        $seconds = max(10, min(self::MAX_SECONDS, $seconds));
        $this->stop();
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $this->directory));
        }
        @unlink($this->wav());
        @unlink($this->path('frame.json'));
        $channels = max($reference ?? 0, ...$mics);
        $pid = self::detach((new Recorder($device, $channels))->command($seconds, $this->wav()));
        if (null === $pid) {
            throw new \RuntimeException(\sprintf('arecord did not start on "%s".', $device));
        }
        self::write($this->path('state.json'), [
            'pid' => $pid, 'worker' => null, 'device' => $device, 'channels' => max(2, $channels), 'mics' => $mics,
            'reference' => $reference, 'started' => time(), 'seconds' => $seconds, 'source' => null,
            'own' => ['device' => $device, 'mics' => $mics, 'reference' => $reference, 'seconds' => $seconds], 'takes' => [], 'selected' => null,
        ]);
        $this->spawnWorker();

        return $this->status();
    }

    /**
     * Hands the interface to a take that starts recording into $wav: the own arecord ends (SIGKILL after one
     * second) and the worker reads $wav instead. Nothing happens while no analyzer runs, unless "Follow
     * measurements" is on: then an idle analyzer starts, and the take's mics and reference replace the shown ones.
     * Throws when the own arecord cannot be stopped, so the take fails with that reason instead of a busy device.
     * This is the hook of every capture under the measurement lock (RecorderFactory::create()); a phone capture
     * calls it the same way once it records under that lock.
     *
     * @param list<int> $mics      the take's mic inputs, empty when unknown (the shown inputs stay)
     * @param int|null  $reference the take's reference input
     */
    public function follow(string $wav, ?string $device = null, array $mics = [], ?int $reference = null): void
    {
        $state = $this->state();
        $auto = $this->following();
        if (null === $state && (!$auto || null === $device)) {
            return;
        }
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0o775, true);
        }
        $state ??= [
            'pid' => 0, 'worker' => null, 'device' => $device, 'channels' => max(2, $reference ?? 0, ...$mics), 'mics' => [] === $mics ? [1] : $mics,
            'reference' => $reference, 'started' => time(), 'seconds' => self::MAX_SECONDS, 'source' => null, 'followed' => 0,
            'own' => null, 'takes' => [], 'selected' => null,
        ];
        // The source first: a worker step that sees the own arecord gone must already find the take
        $source = str_starts_with($wav, '/') ? $wav : getcwd().'/'.$wav;
        if ($auto) {
            $takes = array_filter($state['takes'], static fn (array $take): bool => $take['source'] !== $source);
            $takes[] = ['source' => $source, 'device' => $device ?? $state['device'], 'mics' => $mics, 'reference' => $reference];
            $state = self::apply(['takes' => \array_slice(array_values($takes), -self::TAKES)] + $state);
        }
        @unlink($this->path('frame.json'));
        self::write($this->path('state.json'), ['source' => $source, 'followed' => time()] + $state);
        self::endCapture($state['pid']);
        if (null === $state['worker'] || !self::alive($state['worker'], 'php')) {
            $this->spawnWorker();
        }
    }

    /**
     * Switches "Follow measurements" on or off; it stays across stop().
     *
     * @return array<string, mixed> the status
     */
    public function setFollow(bool $on): array
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $this->directory));
        }
        self::write($this->path('follow.json'), ['on' => $on]);

        return $this->status();
    }

    /**
     * Whether "Follow measurements" is on.
     */
    public function following(): bool
    {
        return true === ($this->readJson('follow.json')['on'] ?? null);
    }

    /**
     * Shows $mics of a followed take, all of its mics when null, instead of the newest take. Throws
     * InvalidArgumentException for a take or input not in the list.
     *
     * @param list<int>|null $mics
     *
     * @return array<string, mixed> the status
     */
    public function select(string $source, ?array $mics = null): array
    {
        $state = $this->state();
        $take = null === $state ? null : self::take($state['takes'], $source);
        $mics ??= $take['mics'] ?? [];
        if (null === $state || null === $take || [] === $mics || [] !== array_diff($mics, $take['mics'])) {
            throw new \InvalidArgumentException('Choose inputs of a followed take.');
        }
        @unlink($this->path('frame.json'));
        self::write($this->path('state.json'), self::apply(['selected' => ['source' => $source, 'mics' => array_values(array_unique($mics))]] + $state));

        return $this->status();
    }

    /**
     * What the worker does after a followed take in follow mode: "resume" the own capture, "stop" when there was
     * none, or null to keep showing the take. Both only once no measurement lock has been held since $freeSince
     * for SHOT_GAP seconds and the newest take has not grown for as long, so the shots of one run stay followed.
     */
    public function resume(?float $freeSince, float $now): ?string
    {
        $state = $this->state();
        if (null === $state || null === $state['source'] || !$this->following() || null === $freeSince || $now - $freeSince <= self::SHOT_GAP) {
            return null;
        }
        $newest = [] === $state['takes'] ? $state['source'] : $state['takes'][\count($state['takes']) - 1]['source'];
        if (!$this->idle($newest, $state['followed'], self::SHOT_GAP)) {
            return null;
        }

        return null === $state['own'] ? 'stop' : 'resume';
    }

    /**
     * Whether a measurement holds a lock next to the bridge socket (Playback::lockPath() of any DSP), read from
     * /proc/locks so the analyzer never blocks a measurement itself.
     */
    public function lockHeld(): bool
    {
        $files = null === $this->socket ? [] : (glob(\dirname($this->socket).'/*.measure.lock') ?: []);

        return [] !== array_filter($files, FileLock::held(...));
    }

    /**
     * The pid of the own live capture (Start), which holds the audio interface; null while none runs, also while a
     * take is followed, since the take's arecord holds the interface then.
     */
    public function livePid(): ?int
    {
        $state = $this->state();

        return null !== $state && null === $state['source'] && self::alive($state['pid'], 'arecord') ? $state['pid'] : null;
    }

    /**
     * Throws before a recording that does not hand over the interface (follow()) while the own live capture holds
     * it, so the recording fails before it changes anything instead of with arecord's "Device or resource busy".
     * Never stops the capture.
     */
    public function refuseWhileLive(): void
    {
        if (null !== $this->livePid()) {
            throw new \RuntimeException('The realtime analyzer listens and holds the audio interface. Stop it with the Stop button of the Analyzer tab or POST /api/analyzer/stop, then start again.');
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
     * {running, following, ended, device, mics, mic, reference, remaining, follow, takes, selected, shot_gap} of the
     * last capture, running false when none runs. mic is the first of mics; following: a take's WAV is read; ended:
     * the newest take stopped writing it; follow: "Follow measurements" is on; takes: the followed takes, oldest
     * first; selected: the shown take and inputs while takes are listed.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $state = $this->state();
        $newest = null === $state || [] === $state['takes'] ? $state['source'] ?? null : $state['takes'][\count($state['takes']) - 1]['source'];
        $following = null !== $state && null !== $newest && !$this->idle($newest, $state['followed']);
        $capturing = null !== $state && null === $state['source'] && self::alive($state['pid'], 'arecord');
        $running = $following || $capturing;

        return [
            'running' => $running,
            'following' => $following,
            'ended' => null !== $state && null !== $state['source'] && !$following,
            'device' => $state['device'] ?? null,
            'mics' => $state['mics'] ?? [],
            'mic' => $state['mics'][0] ?? null,
            'reference' => $state['reference'] ?? null,
            'remaining' => $capturing ? max(0, $state['started'] + $state['seconds'] - time()) : 0,
            'follow' => $this->following(),
            'takes' => array_map(static fn (array $take): array => ['name' => basename($take['source'], '.wav')] + $take, $state['takes'] ?? []),
            'selected' => null === $state || [] === $state['takes'] ? null : ['source' => $state['source'], 'mics' => $state['mics']],
            'shot_gap' => self::SHOT_GAP,
        ];
    }

    /**
     * Asks the worker for these settings and returns the newest frame it wrote, null before its first. The frame
     * carries the settings it was computed with, which lag one interval behind a change. $delay is removed from
     * every mic, $delays by input instead of it.
     *
     * @param array<int, int> $delays
     *
     * @return array<string, mixed>|null
     */
    public function frame(int $size, string $window, int $perOctave, int $delay, float $interval = 0.5, array $delays = []): ?array
    {
        if (null === $this->state()) {
            throw new \RuntimeException('The analyzer is not running.');
        }
        $settings = self::settings(['size' => $size, 'window' => $window, 'per_octave' => $perOctave, 'delay' => $delay, 'delays' => $delays, 'interval' => $interval]);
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
        $mics = $state['mics'];
        $file = $state['source'] ?? $this->wav();
        // The reference: the take's played signal (aplay's start offset is part of the delay) or its input
        $refFile = $play ?? $file;
        $refChannels = null === $play && null !== $state['reference'] ? [$state['reference']] : null;
        $source = null !== $play ? 'played' : (null === $state['reference'] ? null : 'input');
        $origin = $state['source'].'|'.$source;
        $started = hrtime(true);
        try {
            $tail = WavTail::newest($file, $settings['size'], $mics);
            if (null === $tail) {
                return null;
            }
            $end = $tail['end'];
            $length = \count($tail['samples'][$mics[0]]);
            // Mics with the same removed delay share one reference window and its FFT
            $groups = [];
            foreach ($mics as $input) {
                $groups[$settings['delays'][$input] ?? $settings['delay']][$input] = $tail['samples'][$input];
            }
            $computed = [];
            foreach ($groups as $delay => $group) {
                $reference = null;
                if (null !== $source) {
                    // Delay line: the reference window ends the removed delay earlier than the mic window
                    $read = WavTail::range($refFile, $end - $length - $delay, $length, $refChannels);
                    $reference = null !== $read && $read['rate'] === $tail['rate'] ? $read['samples'] : null;
                }
                $computed[] = AnalyzerFrame::computeMany($group, $reference, $settings['size'], $settings['window'], $settings['per_octave'], $tail['rate']);
            }
            if (null !== $source && 1 === $seq % DelaySearch::EVERY) {
                $this->searchDelay($mics[intdiv($seq, DelaySearch::EVERY) % \count($mics)], $origin, $file, $refFile, $refChannels, $end, $tail['rate']);
            }
        } catch (\InvalidArgumentException) {
            $frame = ['error' => \sprintf('This take records no input %d.', max($state['reference'] ?? 0, ...$mics)), 'seq' => $seq, 'settings' => $settings];
            self::write($this->path('frame.json'), $frame);

            return $frame;
        }
        $found = null !== $this->search && $origin === $this->search['origin'] ? $this->search['found'] : [];
        $entries = [];
        foreach ($computed as $group) {
            foreach ($group['mics'] as $input => $one) {
                $entries[$input] = ['input' => $input, 'mic' => $one['mic'], 'ref' => $group['ref'], 're' => $one['re'], 'im' => $one['im'], 'rms' => $one['rms'],
                    'delay' => $found[$input]['delay'] ?? null, 'polarity' => $found[$input]['polarity'] ?? null];
            }
        }
        $frame = [
            'freqs' => $computed[0]['freqs'],
            'mics' => array_map(static fn (int $input): array => $entries[$input], $mics),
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
     * Searches the delay of one mic input over DelaySearch's windows ending at frame $end and keeps it per input;
     * a new take or reference forgets the results of all inputs.
     *
     * @param non-empty-list<int>|null $refChannels
     */
    private function searchDelay(int $input, string $origin, string $file, string $refFile, ?array $refChannels, int $end, int $rate): void
    {
        if (null === $this->search || $origin !== $this->search['origin']) {
            $this->search = ['origin' => $origin, 'found' => []];
        }
        $mic = WavTail::range($file, $end - DelaySearch::SPAN, DelaySearch::SPAN, [$input]);
        $reference = WavTail::range($refFile, $end - DelaySearch::SPAN - DelaySearch::RANGE, DelaySearch::SPAN + DelaySearch::RANGE, $refChannels);
        $found = null !== $mic && null !== $reference && $reference['rate'] === $rate ? DelaySearch::find($mic['samples'], $reference['samples']) : null;
        if (null === $found) {
            unset($this->search['found'][$input]);
        } else {
            $this->search['found'][$input] = $found;
        }
    }

    /**
     * The worker loop: a step every interval until the capture ends or is stopped.
     */
    public function run(?\Closure $sleep = null): void
    {
        $sleep ??= static fn (float $seconds) => usleep((int) ($seconds * 1e6));
        $freeSince = null;
        for ($seq = 1;; ++$seq) {
            $began = microtime(true);
            $frame = $this->step($seq);
            $state = $this->state();
            if (false === $frame || null === $state) {
                return;
            }
            if (null !== $state['source'] && $this->following()) {
                $freeSince = $this->lockHeld() ? null : $freeSince ?? microtime(true);
                $next = $this->resume($freeSince, microtime(true));
                if ('stop' === $next || ('resume' === $next && !$this->restartOwn($state))) {
                    @unlink($this->path('state.json'));

                    return;
                }
            } elseif (null !== $state['source']) {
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
     * Settings with defaults, checked; throws InvalidArgumentException on a bad value. delay is removed from every
     * mic, delays by input instead of it.
     *
     * @param array<mixed> $values
     *
     * @return array{size: int, window: string, per_octave: int, delay: int, delays: array<int, int>, interval: float}
     */
    public static function settings(array $values): array
    {
        $settings = [
            'size' => \is_int($values['size'] ?? null) ? $values['size'] : 8192,
            'window' => \is_string($values['window'] ?? null) ? $values['window'] : 'hann',
            'per_octave' => \is_int($values['per_octave'] ?? null) ? $values['per_octave'] : 12,
            'delay' => \is_int($values['delay'] ?? null) ? $values['delay'] : 0,
            'delays' => [],
            'interval' => is_numeric($values['interval'] ?? null) ? (float) $values['interval'] : 0.5,
        ];
        foreach (\is_array($values['delays'] ?? null) ? $values['delays'] : [] as $input => $delay) {
            if (!\is_int($input) || $input < 1 || $input > 32 || !\is_int($delay) || $delay < 0 || $delay > DelaySearch::RANGE) {
                throw new \InvalidArgumentException(\sprintf('Each delay is an input from 1 to 32 with 0 to %d samples.', DelaySearch::RANGE));
            }
            $settings['delays'][$input] = $delay;
        }
        ksort($settings['delays']);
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
     * Restarts the own capture of Start after followed takes; false when arecord does not start.
     *
     * @param array<string, mixed> $state
     */
    private function restartOwn(array $state): bool
    {
        $own = $state['own'];
        @unlink($this->wav());
        @unlink($this->path('frame.json'));
        $channels = max($own['reference'] ?? 0, ...$own['mics']);
        $pid = self::detach((new Recorder($own['device'], $channels))->command($own['seconds'], $this->wav()));
        if (null === $pid) {
            return false;
        }
        self::write($this->path('state.json'), [
            'pid' => $pid, 'device' => $own['device'], 'channels' => max(2, $channels), 'mics' => $own['mics'], 'reference' => $own['reference'],
            'started' => time(), 'seconds' => $own['seconds'], 'source' => null, 'takes' => [], 'selected' => null,
        ] + $state);

        return true;
    }

    /**
     * The state showing the selected take and inputs, else every mic of the newest take; a take without known mics
     * keeps the shown inputs. A reference input listed among the mics is dropped from them, or, when it is the only
     * one, shown as the mic without a reference.
     *
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private static function apply(array $state): array
    {
        $selected = $state['selected'];
        $take = null === $selected ? null : self::take($state['takes'], $selected['source']);
        if (null === $take) {
            $selected = null;
            $take = $state['takes'][\count($state['takes']) - 1];
        }
        $mics = $selected['mics'] ?? $take['mics'];
        $others = array_values(array_diff($mics, [$take['reference']]));
        $inputs = match (true) {
            [] === $mics => [],
            [] === $others => ['mics' => array_values($mics), 'reference' => null],
            default => ['mics' => $others, 'reference' => $take['reference']],
        };

        return ['source' => $take['source'], 'device' => $take['device'], 'selected' => $selected] + $inputs + $state;
    }

    /**
     * @param list<array{source: string, device: string, mics: list<int>, reference: int|null}> $takes
     *
     * @return array{source: string, device: string, mics: list<int>, reference: int|null}|null
     */
    private static function take(array $takes, string $source): ?array
    {
        foreach ($takes as $take) {
            if ($take['source'] === $source) {
                return $take;
            }
        }

        return null;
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
        $worker = false === $php ? null : self::detach(self::workerCommand($php, $this->console, $this->workerCpus));
        $state = $this->state();
        if (null !== $state) {
            self::write($this->path('state.json'), ['worker' => $worker] + $state);
        }
    }

    /**
     * The worker's command line: niced, and pinned with taskset to $cpus when that is a CPU list such as 2-4 or
     * 2,3,5. Anything else pins nothing, so a wrong setting slows the worker at worst but never stops it.
     *
     * @return non-empty-list<string>
     */
    public static function workerCommand(string $php, string $console, ?string $cpus): array
    {
        $command = ['nice', '-n', (string) self::NICE, $php, $console, 'sdwa5-dsp:analyzer-worker'];
        $cpus = trim((string) $cpus);

        return 1 === preg_match('/^\d+(-\d+)?(,\d+(-\d+)?)*$/', $cpus) ? ['taskset', '-c', $cpus, ...$command] : $command;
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
     * Whether a followed take's file is unchanged, or still or again missing, for $seconds since the hand-over.
     */
    private function idle(string $source, int $followed, int $seconds = self::FOLLOW_IDLE): bool
    {
        clearstatcache(true, $source);
        $changed = @filemtime($source);

        return time() - max(false === $changed ? 0 : $changed, $followed) > $seconds;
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
     * @return array{pid: int, worker: int|null, device: string, channels: int, mics: non-empty-list<int>, reference: int|null, started: int, seconds: int, source: string|null, followed: int, own: array{device: string, mics: non-empty-list<int>, reference: int|null, seconds: int}|null, takes: list<array{source: string, device: string, mics: list<int>, reference: int|null}>, selected: array{source: string, mics: non-empty-list<int>}|null}|null
     */
    private function state(): ?array
    {
        $state = $this->readJson('state.json');
        $mics = \is_array($state) ? self::mics($state) : null;
        if (null === $state || null === $mics || !\is_int($state['pid'] ?? null) || !\is_string($state['device'] ?? null)) {
            return null;
        }
        $reference = $state['reference'] ?? null;
        $worker = $state['worker'] ?? null;
        $own = $state['own'] ?? null;
        $ownMics = \is_array($own) ? self::mics($own) : null;
        $own = \is_array($own) && \is_string($own['device'] ?? null) && null !== $ownMics ? [
            'device' => $own['device'], 'mics' => $ownMics, 'reference' => \is_int($own['reference'] ?? null) ? $own['reference'] : null,
            'seconds' => \is_int($own['seconds'] ?? null) ? $own['seconds'] : self::MAX_SECONDS,
        ] : null;
        $takes = [];
        foreach (\is_array($state['takes'] ?? null) ? $state['takes'] : [] as $take) {
            if (\is_array($take) && \is_string($take['source'] ?? null) && \is_string($take['device'] ?? null)) {
                $takes[] = [
                    'source' => $take['source'], 'device' => $take['device'],
                    'mics' => array_values(array_filter(\is_array($take['mics'] ?? null) ? $take['mics'] : [], 'is_int')),
                    'reference' => \is_int($take['reference'] ?? null) ? $take['reference'] : null,
                ];
            }
        }
        $selected = $state['selected'] ?? null;
        $selectedMics = \is_array($selected) ? self::mics($selected) : null;
        $selected = \is_array($selected) && \is_string($selected['source'] ?? null) && null !== $selectedMics ? ['source' => $selected['source'], 'mics' => $selectedMics] : null;

        return [
            'pid' => $state['pid'],
            'worker' => \is_int($worker) ? $worker : null,
            'device' => $state['device'],
            'channels' => \is_int($state['channels'] ?? null) ? $state['channels'] : 2,
            'mics' => $mics,
            'reference' => \is_int($reference) ? $reference : null,
            'started' => \is_int($state['started'] ?? null) ? $state['started'] : 0,
            'seconds' => \is_int($state['seconds'] ?? null) ? $state['seconds'] : 0,
            'source' => \is_string($state['source'] ?? null) ? $state['source'] : null,
            'followed' => \is_int($state['followed'] ?? null) ? $state['followed'] : 0,
            'own' => $own,
            'takes' => $takes,
            'selected' => $selected,
        ];
    }

    /**
     * The mic inputs of a stored record: its mics, or its single mic as written before 1.69.0; null for neither.
     *
     * @param array<mixed> $record
     *
     * @return non-empty-list<int>|null
     */
    private static function mics(array $record): ?array
    {
        $mics = \is_array($record['mics'] ?? null) ? array_values(array_filter($record['mics'], 'is_int')) : [];
        if ([] !== $mics) {
            return $mics;
        }

        return \is_int($record['mic'] ?? null) ? [$record['mic']] : null;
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
