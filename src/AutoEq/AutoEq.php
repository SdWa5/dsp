<?php

namespace App\AutoEq;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Measurement\Interrupt;
use App\Measurement\Levels;
use App\Measurement\Playback;
use App\Measurement\RecorderFactory;
use App\Measurement\Response;
use App\Measurement\Solo;
use App\Measurement\Spectrum;
use App\Measurement\TestTone;
use App\Measurement\WavReader;
use App\Model\Device;
use App\Protocol\Channel;
use App\Protocol\Commands;
use App\Protocol\Frame;
use App\Tuning\Settle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The steps of the supervised auto EQ, shared by sdwa5-dsp:autoeq and the browser editor.
 *
 * Every recording is self-contained: it bypasses the bands the auto EQ owns on the chosen outputs and plays
 * the device's pink noise through Playback, which pauses the gain riders and puts tone, bands and riders back
 * whatever happens. Between recordings the device is exactly as it was. Only apply() changes it for good, and
 * revert() undoes that from the backup taken at the start.
 */
final class AutoEq
{
    /** PEQ types that belong to the system tuning, see kept(). */
    public const KEPT_TYPES = [3 => 'low pass', 4 => 'high pass', 5 => 'first-order allpass', 6 => 'second-order allpass'];

    public const PINK_NOISE = TestTone::PINK;
    private const SESSION = 'session.json';

    private readonly Playback $playback;

    public function __construct(
        private readonly BridgeClient $bridge,
        #[Autowire('%sdwa5_dsp.autoeq_dir%')]
        private readonly string $directory,
        private readonly RecorderFactory $recorders = new RecorderFactory(),
        ?Interrupt $interrupt = null,
    ) {
        $this->playback = new Playback($bridge, interrupt: $interrupt, quiet: Playback::QUIET);
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function recorders(): RecorderFactory
    {
        return $this->recorders;
    }

    /**
     * @return array<mixed>
     */
    public function state(): array
    {
        $state = $this->bridge->request('state');
        if (!\is_array($state)) {
            throw new BridgeException('The bridge sent no device state.', 409);
        }

        return $state;
    }

    /**
     * What makes a measurement of these outputs misleading: an output at compressor 1:1.0 with a gain other than
     * 0 dB adds the spectrum mirrored at 24 kHz, which the fit would try to correct (Solo::exaggeratedGain()).
     *
     * With $bands, also names the active pass and allpass bands among the owned ones, which stay as they are.
     *
     * @param array<mixed> $state
     * @param list<int>    $outputs
     *
     * @return list<string>
     */
    public static function warnings(array $state, array $outputs, int $bands = 0): array
    {
        $warnings = [];
        foreach ($outputs as $channel) {
            $output = $state['outputs'][$channel - Channel::INPUTS] ?? null;
            if (\is_array($output) && null !== ($warning = Solo::exaggeratedGain($channel, $output))) {
                $warnings[] = $warning.' Set Limit, or 1:1.1 from +20 dB, before measuring.';
            }
            if ($bands > 0 && \is_array($output)) {
                foreach (\array_slice(self::bands($state, $channel), 0, $bands, true) as $n => $band) {
                    if (self::kept($band)) {
                        $warnings[] = self::keptWarning($channel, $n, $band['type']);
                    }
                }
            }
        }

        return $warnings;
    }

    /**
     * Whether a PEQ band belongs to the system tuning: an active Low Pass, High Pass, Allpass1 or Allpass2. The
     * auto EQ and the tuning EQ steps neither bypass, count nor write such a band.
     *
     * @param array{type: int, bypass: bool} $band
     */
    public static function kept(array $band): bool
    {
        return isset(self::KEPT_TYPES[$band['type']]) && !$band['bypass'];
    }

    public static function keptWarning(int $channel, int $n, int $type): string
    {
        return \sprintf('Band %d of %s holds a %s and stays as it is.', $n + 1, Channel::label($channel), self::KEPT_TYPES[$type] ?? 'filter');
    }

    /**
     * The owned bands 1 to $bands of an output that the auto EQ may use, keyed by band index.
     *
     * @param array<mixed> $state
     *
     * @return array<int, array{gain: int, freq: int, q: int, type: int, bypass: bool}>
     */
    public static function free(array $state, int $channel, int $bands): array
    {
        return array_filter(\array_slice(self::bands($state, $channel), 0, $bands, true), static fn (array $band): bool => !self::kept($band));
    }

    /**
     * How many bands the fit may use: the fewest free owned bands of the outputs, all $bands without outputs.
     *
     * @param array<mixed> $state
     * @param list<int>    $outputs
     */
    public static function fitBands(array $state, array $outputs, int $bands): int
    {
        $free = min([$bands, ...array_map(static fn (int $channel): int => \count(self::free($state, $channel, $bands)), $outputs)]);
        if (0 === $free) {
            throw new \RuntimeException(\sprintf('Bands 1 to %d hold pass or allpass filters on every output, so none is free for the auto EQ.', $bands));
        }

        return $free;
    }

    /**
     * Saves the device state as a preset file that also names the corrected outputs, and returns its path.
     *
     * @param array<mixed> $state
     * @param list<int>    $outputs
     */
    public function backup(array $state, array $outputs, string $stamp): string
    {
        $path = $this->path('backup-'.$stamp.'.json');
        $data = ['format' => Device::FILE_FORMAT, 'version' => Device::FILE_VERSION, 'autoeq' => ['outputs' => $outputs], 'device' => $state];
        file_put_contents($path, json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * The inputs of the interface the mics are on, 1-based: one, or a list such as 5,6 for two mics recorded at
     * once. The only check of this rule; the CLI, the API and Session use it.
     *
     * @return non-empty-list<int>
     */
    public static function micChannels(mixed $value): array
    {
        $items = match (true) {
            \is_int($value) => [$value],
            \is_string($value) => explode(',', $value),
            \is_array($value) => array_values($value),
            default => null,
        };
        $channels = [];
        foreach ($items ?? [] as $item) {
            $item = \is_string($item) ? trim($item) : $item;
            if (\is_string($item) && preg_match('/^\d+$/', $item)) {
                $item = (int) $item;
            }
            if (!\is_int($item) || $item < 1 || $item > 32 || \in_array($item, $channels, true)) {
                $channels = [];
                break;
            }
            $channels[] = $item;
        }
        if ([] === $channels) {
            throw new \InvalidArgumentException(\sprintf('The mic channels are distinct inputs from 1 to 32, e.g. 5 or 5,6, got "%s".', \is_array($value) ? implode(',', array_map(strval(...), array_filter($value, 'is_scalar'))) : (\is_scalar($value) ? (string) $value : get_debug_type($value))));
        }

        return $channels;
    }

    /**
     * Records one mic position with pink noise and the owned bands bypassed, then restores the device. The
     * recording holds every input up to the highest mic channel. $interrupt, such as the countdown overlay's Cancel,
     * stops it the way Playback stops on a signal.
     *
     * @param list<int>           $outputs
     * @param non-empty-list<int> $micChannels
     */
    public function record(array $outputs, int $bands, string $device, array $micChannels, int $seconds, float $settle, string $path, ?Interrupt $interrupt = null): string
    {
        $recorder = $this->recorders->create($device, max($micChannels), $micChannels);
        $playback = null === $interrupt ? $this->playback : new Playback($this->bridge, interrupt: $interrupt, quiet: Playback::QUIET);

        // The state to restore is read under the lock, so it never holds the tone or the bands of another take
        return $playback->exclusive(function () use ($playback, $recorder, $outputs, $bands, $seconds, $settle, $path): string {
            $state = $this->state();
            $bypass = [];
            foreach ($outputs as $channel) {
                foreach (self::free($state, $channel, $bands) as $n => $band) {
                    $bypass[] = Commands::peq($channel, $n, $band['gain'], $band['freq'], $band['q'], $band['type'], true);
                }
            }
            $original = TestTone::fromState($state);

            return $playback->run(
                $bypass, new TestTone(TestTone::PINK, $original->freq), $original, self::peqFrames($state, $outputs, $bands), $settle,
                static fn (): string => $recorder->record($seconds, $path),
            );
        });
    }

    /**
     * The file of a session's next recording, past every one it recorded before, also the removed ones.
     */
    public function recordingPath(string $kind, string $session): string
    {
        $n = \count(glob($this->path($kind.'-'.$session.'-*.wav')) ?: []);
        do {
            $path = $this->path(\sprintf('%s-%s-%d.wav', $kind, $session, ++$n));
        } while (file_exists($path));

        return $path;
    }

    /**
     * The warnings for mics that clipped in a recording, which the fit would take for the room.
     *
     * @param list<int> $micChannels
     *
     * @return list<string>
     */
    public static function clipWarnings(string $wav, array $micChannels): array
    {
        return array_values(array_filter(array_map(
            static fn (int $channel): ?string => Levels::of(WavReader::read($wav, $channel)['samples'])->clipWarning(\sprintf('Mic input %d', $channel)),
            $micChannels,
        )));
    }

    /**
     * Spectrum of one recording on Response::grid(). Two mics recorded at once count like two positions and are
     * power-averaged, each without its own calibration from $calibrations first; a calibration shared by every mic
     * can instead be applied later by average().
     *
     * @param non-empty-list<int>  $micChannels
     * @param array<int, Response> $calibrations mic input => its calibration curve
     */
    public static function spectrum(string $wav, array $micChannels, array $calibrations = []): Response
    {
        $spectra = array_map(static function (int $channel) use ($wav, $calibrations): Response {
            $recording = WavReader::read($wav, $channel);
            $spectrum = (new Spectrum())->analyse($recording['samples'], $recording['rate'], Response::grid());

            return isset($calibrations[$channel]) ? $spectrum->minus($calibrations[$channel]) : $spectrum;
        }, $micChannels);

        return 1 === \count($spectra) ? $spectra[0] : Response::average($spectra);
    }

    /**
     * Power average of the spectra, minus the mic calibration.
     *
     * @param list<Response> $spectra
     */
    public static function average(array $spectra, ?Response $calibration): Response
    {
        if ([] === $spectra) {
            throw new \InvalidArgumentException('Nothing to analyse. Record or upload at least one measurement.');
        }
        $average = Response::average($spectra);

        return null === $calibration ? $average : $average->minus($calibration);
    }

    /**
     * The fit with the curves the editor draws, all on Response::grid(): the measurement at the target's
     * level, the target, the EQ and the predicted result.
     *
     * @return array<string, mixed>
     */
    public static function describe(Response $measured, TargetCurve $target, FitSettings $settings, FitResult $result): array
    {
        $grid = Response::grid();
        $measured = $measured->resample($grid);
        $goal = $target->on($grid);
        $offset = $goal->mean($settings->low, $settings->high) - $measured->mean($settings->low, $settings->high);
        $eq = array_map(static fn (float $f): float => array_sum(array_map(static fn (FittedBand $b): float => $b->responseAt($f), $result->bands)), $grid);
        // Phase of the fitted bands together, wrapped to -180..180
        $phase = array_map(static fn (float $f): float => fmod(fmod(array_sum(array_map(static fn (FittedBand $b): float => $b->phaseAt($f), $result->bands)) + 180, 360) + 360, 360) - 180, $grid);
        $round = static fn (array $values): array => array_map(static fn (float $v): float => round($v, 2), $values);

        return [
            'target' => $target->describe(),
            'bands' => array_map(static fn (FittedBand $b): array => $b->toArray(), $result->bands),
            'freqs' => $round($grid),
            'measured' => $round(array_map(static fn (float $v): float => $v + $offset, $measured->db)),
            'goal' => $round($goal->db),
            'eq' => $round($eq),
            'eq_phase' => array_map(static fn (float $v): float => round($v, 1), $phase),
            'after' => $round(array_map(static fn (float $v, float $e): float => $v + $offset + $e, $measured->db, $eq)),
            'rms_before' => round(FitResult::rms($result->before), 2),
            'peak_before' => round(FitResult::peak($result->before), 2),
            'rms_after' => round(FitResult::rms($result->after), 2),
            'peak_after' => round(FitResult::peak($result->after), 2),
        ];
    }

    /**
     * Writes the fitted bands into the free owned bands from band 1 up, refused while a measurement runs. The other free bands are set flat and
     * bypassed; pass and allpass bands stay (kept()).
     *
     * @param array<mixed>     $state
     * @param list<int>        $outputs
     * @param list<FittedBand> $fitted
     */
    public function apply(array $state, array $outputs, int $bands, array $fitted): void
    {
        $wanted = [];
        foreach ($outputs as $channel) {
            $free = self::free($state, $channel, $bands);
            if (\count($fitted) > \count($free)) {
                throw new \InvalidArgumentException(\sprintf('%s has %d free bands for %d fitted ones. Its bands changed since the fit, so fit again.', Channel::label($channel), \count($free), \count($fitted)));
            }
            $k = 0;
            foreach ($free as $n => $band) {
                $fit = $fitted[$k++] ?? null;
                $wanted[$channel][$n] = null === $fit
                    ? ['gain' => 120, 'bypass' => true] + $band
                    : ['gain' => $fit->gain, 'freq' => $fit->freq, 'q' => $fit->q, 'type' => 0, 'bypass' => false];
            }
        }
        $this->write($wanted);
    }

    /**
     * Restores all PEQ bands of the outputs from a backup: the outputs given, else the ones the backup names,
     * else all outputs. Returns the outputs restored.
     *
     * @param list<int>|null $outputs
     *
     * @return list<int>
     */
    public function revert(string $path, ?array $outputs = null): array
    {
        $data = json_decode((string) @file_get_contents($path), true, 64, \JSON_THROW_ON_ERROR);
        if (!\is_array($data) || Device::FILE_FORMAT !== ($data['format'] ?? null) || !\is_array($data['device'] ?? null)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a sdwa5-dsp backup.', basename($path)));
        }
        $named = \is_array($data['autoeq'] ?? null) ? array_values(array_filter((array) ($data['autoeq']['outputs'] ?? []), 'is_int')) : [];
        $outputs ??= [] !== $named ? $named : range(Channel::output(1), Channel::output(Channel::OUTPUTS));
        $wanted = [];
        foreach ($outputs as $channel) {
            $wanted[$channel] = self::free($data['device'], $channel, 7);
        }
        $this->write($wanted);

        return $outputs;
    }

    /**
     * The backups in the directory, newest first.
     *
     * @return list<array{file: string, time: int, outputs: list<int>}>
     */
    public function backups(int $limit = 20): array
    {
        $files = glob($this->directory.'/backup-*.json') ?: [];
        rsort($files);
        $backups = [];
        foreach (\array_slice($files, 0, $limit) as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            $outputs = \is_array($data) && \is_array($data['autoeq'] ?? null) ? array_values(array_filter((array) ($data['autoeq']['outputs'] ?? []), 'is_int')) : [];
            $backups[] = ['file' => basename($file), 'time' => (int) filemtime($file), 'outputs' => $outputs];
        }

        return $backups;
    }

    /**
     * A file of the directory by its base name, null for anything else.
     */
    public function file(string $name): ?string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
            return null;
        }
        $path = $this->directory.'/'.$name;

        return is_file($path) ? $path : null;
    }

    /**
     * A new path in the directory, which is created when missing.
     */
    public function path(string $name): string
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $this->directory));
        }

        return $this->directory.'/'.$name;
    }

    public function session(): ?Session
    {
        $file = $this->directory.'/'.self::SESSION;
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        try {
            return \is_array($data) ? Session::fromArray($data) : null;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    public function saveSession(Session $session): void
    {
        file_put_contents($this->path(self::SESSION), json_encode($session->toArray(), \JSON_THROW_ON_ERROR));
    }

    public function clearSession(): void
    {
        @unlink($this->directory.'/'.self::SESSION);
    }

    /**
     * Writes bands by output channel and band index, reads the device again and throws when one is missing. Refused
     * while a measurement runs.
     *
     * @param array<int, array<int, array{gain: int, freq: int, q: int, type: int, bypass: bool}>> $wanted
     */
    private function write(array $wanted): void
    {
        $frames = [];
        foreach ($wanted as $channel => $bands) {
            foreach ($bands as $n => $band) {
                $frames[] = self::hex(Commands::peq($channel, $n, $band['gain'], $band['freq'], $band['q'], $band['type'], $band['bypass']));
            }
        }
        if ([] === $frames) {
            return;
        }
        $this->playback->exclusive(function () use ($wanted, $frames): void {
            $this->bridge->request('write', ['frames' => $frames]);
            $state = Settle::reread($this->bridge);
            $missing = [];
            foreach ($wanted as $channel => $bands) {
                $now = self::bands($state, $channel);
                foreach ($bands as $n => $band) {
                    // Equal keys and values, the order does not matter
                    if ($band != ($now[$n] ?? null)) {
                        $missing[] = \sprintf('%s band %d', Channel::label($channel), $n + 1);
                    }
                }
            }
            if ([] !== $missing) {
                throw new BridgeException(\sprintf('The device did not take %s. Try again.', implode(', ', $missing)), 502);
            }
        });
    }

    /**
     * The PEQ bands of an output from a device state.
     *
     * @param array<mixed> $state
     *
     * @return list<array{gain: int, freq: int, q: int, type: int, bypass: bool}>
     */
    public static function bands(array $state, int $channel): array
    {
        $peq = \is_array($state['outputs'] ?? null) && \is_array($state['outputs'][$channel - 8] ?? null) ? ($state['outputs'][$channel - 8]['peq'] ?? null) : null;
        if (!\is_array($peq)) {
            throw new \InvalidArgumentException(\sprintf('The device state has no PEQ for %s.', Channel::label($channel)));
        }
        $bands = [];
        foreach ($peq as $band) {
            if (!\is_array($band)) {
                continue;
            }
            $bands[] = [
                'gain' => \is_int($band['gain'] ?? null) ? $band['gain'] : 120,
                'freq' => \is_int($band['freq'] ?? null) ? $band['freq'] : 100,
                'q' => \is_int($band['q'] ?? null) ? $band['q'] : 25,
                'type' => \is_int($band['type'] ?? null) ? $band['type'] : 0,
                'bypass' => true === ($band['bypass'] ?? false),
            ];
        }

        return $bands;
    }

    public static function hex(Frame $frame): string
    {
        return Playback::hex($frame);
    }

    /**
     * The free owned PEQ bands of the outputs as the state holds them.
     *
     * @param array<mixed> $state
     * @param list<int>    $outputs
     *
     * @return list<Frame>
     */
    private static function peqFrames(array $state, array $outputs, int $bands): array
    {
        $frames = [];
        foreach ($outputs as $channel) {
            foreach (self::free($state, $channel, $bands) as $n => $band) {
                $frames[] = Commands::peq($channel, $n, $band['gain'], $band['freq'], $band['q'], $band['type'], $band['bypass']);
            }
        }

        return $frames;
    }
}
