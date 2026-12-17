<?php

namespace App\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Measurement\Decay;
use App\Measurement\Duplex;
use App\Measurement\Excitation;
use App\Measurement\Levels;
use App\Measurement\Playback;
use App\Measurement\Response;
use App\Measurement\SoftwareOutputs;
use App\Measurement\TakeFile;
use App\Measurement\Transfer;
use App\Measurement\TransferFunction;
use App\Measurement\WavReader;
use App\Measurement\WavWriter;
use App\Protocol\Channel;
use App\Protocol\Scale;

/**
 * Measures on any sound card with one mic and no loopback: the outputs of the simulated device play in software
 * (SoftwareOutputs) on the channels of the laptop, and one recording holds every shot of a take.
 *
 * aplay and arecord start at an unknown offset, which is the same for every shot of a recording and cancels in
 * every difference between them. The reference of a shot is the known periodic excitation. A shot plays GUARD
 * samples before its analysed part, which covers the start offset, the sound's travel and the decay of the shot
 * before. The rig reads the bridge state and never writes to it, and runs on the simulated device only.
 *
 * Without a fixed seed every take draws a fresh one, so the spectral dips and distortion products of one noise
 * realisation do not repeat across the takes of a set; the JSON stores the seed played. The period must outlast
 * the room's decay, else the response time-aliases: the silent tail after the last shot is one period long, and
 * a decay that reaches its end gets a warning (Decay).
 *
 * The silent lead gives the take's background noise, and the JSON stores the SNR per octave of every shot (Snr).
 *
 * With several mic inputs the recording holds them all, and each is analysed against the same excitation, see
 * TakeSet; the first mic drives the live view, the arrival check and the decay warning.
 *
 * A take counts as done once its JSON exists. The WAV files of a failed take are overwritten by its retry.
 */
final class LaptopRig implements Rig
{
    public const LEAD = 24000;
    public const GUARD = 32768;
    public const TAIL = 24000;
    private const PEAK = -1.0;

    /**
     * @param non-empty-list<int>                              $micChannels  captured channels with a mic (1-based), first mic first
     * @param array<int, int>                                  $map          DSP output channel index => laptop playback channel (1-based)
     * @param array<int, array{file: string, curve: Response}> $calibrations mic input => its calibration, see Calibration::files()
     */
    public function __construct(
        private readonly BridgeClient $bridge,
        private readonly Duplex $duplex,
        private readonly string $directory,
        private readonly string $playbackDevice,
        private readonly string $captureDevice,
        private readonly array $micChannels = [1],
        private readonly array $map = [8 => 1, 9 => 2],
        private readonly float $levelDb = -20.0,
        private readonly int $periods = 3,
        private readonly ?int $seed = null,
        private readonly int $period = Excitation::PERIOD,
        private readonly array $calibrations = [],
    ) {
        if ($periods < 3) {
            throw new \InvalidArgumentException('A shot needs 3 periods at least for the transfer function.');
        }
        if (!\in_array($period, Excitation::PERIODS, true)) {
            throw new \InvalidArgumentException(\sprintf('The period must be one of %s samples, got %d.', implode(', ', Excitation::PERIODS), $period));
        }
    }

    public function take(array $shots, string $name, ?\Closure $progress = null, ?Live $live = null): TakeSet
    {
        $progress ??= static function (string $line): void {};
        $status = $this->bridge->request('status');
        if (!\is_array($status) || true !== ($status['demo'] ?? null)) {
            throw new BridgeException('The laptop rig plays the settings of the simulated device. Switch the bridge to Demo first.', 409);
        }
        foreach ($shots as $shot) {
            foreach ($shot->outputs as $channel) {
                if (!isset($this->map[$channel])) {
                    throw new \InvalidArgumentException(\sprintf('%s has no laptop channel. Add it to --map, e.g. --map=%s:1.', Channel::label($channel), Channel::name($channel)));
                }
            }
        }
        $files = [];
        foreach (['play' => '.play.wav', 'recording' => '.wav', 'json' => '.json'] as $key => $suffix) {
            $files[$key] = $this->directory.'/'.$name.$suffix;
        }
        if (file_exists($files['json'])) {
            throw new \RuntimeException(\sprintf('%s exists already. Choose another name.', $files['json']));
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $this->directory));
        }
        Settle::wait($this->bridge);

        return (new Playback($this->bridge))->exclusive(fn (): TakeSet => $this->measure($shots, $files, $progress, $live, $this->seed ?? random_int(1, 2 ** 31 - 1)));
    }

    public function describe(): array
    {
        return [
            'rig' => 'laptop',
            'playback' => $this->playbackDevice,
            'capture' => $this->captureDevice,
            'mic_channel' => $this->micChannels[0],
        ] + (1 === \count($this->micChannels) ? [] : ['mic_channels' => $this->micChannels]) + [
            'map' => array_combine(array_map(Channel::name(...), array_keys($this->map)), array_values($this->map)),
            'level' => $this->levelDb,
            'periods' => $this->periods,
            'seed' => $this->seed,
            'period' => $this->period,
        ] + ([] === $this->calibrations ? [] : ['cal' => array_map(static fn (array $c): string => $c['file'], $this->calibrations)]);
    }

    /**
     * @param non-empty-list<Shot>   $shots
     * @param array<string, string>  $files
     * @param \Closure(string): void $progress
     */
    private function measure(array $shots, array $files, \Closure $progress, ?Live $live, int $seed): TakeSet
    {
        if (file_exists($files['json'])) {
            throw new \RuntimeException(\sprintf('%s exists already. Choose another name.', $files['json']));
        }
        TakeFile::setAside($files['play'], 'failed');
        TakeFile::setAside($files['recording'], 'failed');
        $state = $this->bridge->request('state');
        if (!\is_array($state) || !\is_array($state['outputs'] ?? null)) {
            throw new BridgeException('The bridge sent no device state.', 409);
        }
        $period = Excitation::pinkPeriod($seed, $this->levelDb, $this->period);
        $used = array_values(array_unique(array_merge(...array_map(static fn (Shot $shot): array => $shot->outputs, $shots))));
        $renders = $settings = [];
        $warnings = [];
        foreach ($used as $channel) {
            $output = $state['outputs'][$channel - 8];
            $settings[Channel::name($channel)] = $output;
            $renders[$channel] = SoftwareOutputs::render($period, $output);
            $warnings = [...$warnings, ...SoftwareOutputs::warnings($channel, $output)];
        }

        // Timeline per laptop channel: lead, per shot the guard and the analysed periods, tail
        $length = $this->period * $this->periods;
        $laptopChannels = max(2, ...array_values($this->map));
        $play = array_fill(1, $laptopChannels, array_fill(0, self::LEAD, 0.0));
        $starts = [];
        foreach ($shots as $shot) {
            $starts[] = \count($play[1]);
            $mix = array_fill(1, $laptopChannels, null);
            foreach ($shot->outputs as $channel) {
                $tiled = Excitation::tile($renders[$channel], self::GUARD + $length);
                $target = $this->map[$channel];
                $mix[$target] = null === $mix[$target] ? $tiled : array_map(static fn (float $a, float $b): float => $a + $b, $mix[$target], $tiled);
            }
            foreach ($play as $c => $samples) {
                $play[$c] = [...$samples, ...($mix[$c] ?? array_fill(0, self::GUARD + $length, 0.0))];
            }
        }
        $peak = 0.0;
        foreach ($play as $c => $samples) {
            $play[$c] = [...$samples, ...array_fill(0, max(self::TAIL, $this->period), 0.0)];
            $peak = max($peak, max(array_map(abs(...), $play[$c])));
        }
        $limit = 10 ** (self::PEAK / 20);
        if ($peak > $limit) {
            $scale = $limit / $peak;
            $warnings[] = \sprintf('The playback peaked at %+.1f dBFS and was lowered by %.1f dB. Lower --level.', Levels::db($peak), -Levels::db($scale));
            foreach ($play as $c => $samples) {
                $play[$c] = array_map(static fn (float $x): float => $x * $scale, $samples);
            }
        }
        $total = \count($play[1]);
        WavWriter::write($files['play'], array_values($play), 24);
        unset($play, $renders, $mix);

        $seconds = $total / Scale::SAMPLE_RATE;
        $progress(\sprintf('Playing %d shot%s, %.1f s, recording %s…', \count($shots), 1 === \count($shots) ? '' : 's', $seconds, $this->captureDevice));
        $tick = null === $live ? null : function (float $elapsed) use ($live, $shots, $files, $seconds, $length): void {
            // The shot that plays now, from the timeline; the unknown start offset shifts it by under a second
            $k = max(0, min(\count($shots) - 1, intdiv((int) ($elapsed * Scale::SAMPLE_RATE) - self::LEAD, self::GUARD + $length)));
            $live->tick($files['recording'], $this->micChannels[0], null, $shots[$k]->label, $k, $elapsed, $seconds);
        };
        $this->duplex->run($files['play'], $seconds, $this->playbackDevice, $this->captureDevice, max($this->micChannels), $files['recording'], $tick);

        $reference = Excitation::tile($period, $length, self::GUARD % $this->period);
        $function = new TransferFunction();
        $recording = WavReader::read($files['recording'], $this->micChannels[0])['samples'];
        ['transfers' => $transfers, 'levels' => $levels, 'snr' => $snr, 'noise' => $noise, 'warnings' => $own] = $this->analyse($recording, $shots, $starts, $length, $reference, $function, $progress, $live, 'The mic in shot %s', true);
        $warnings = [...$warnings, ...$own];
        $last = \count($shots) - 1;
        $decay = Decay::seconds(\array_slice($recording, $starts[$last] + self::GUARD + $length + $transfers[$last]->lag, $this->period));
        if (null !== $decay && $decay >= Decay::FRACTION * $this->period / Scale::SAMPLE_RATE) {
            $warnings[] = \sprintf('The room decays for %.2f s or longer, which reaches the period of %.2f s and time-aliases the response. Pass --period=%d.', $decay, $this->period / Scale::SAMPLE_RATE, 2 * $this->period);
        }
        unset($recording);
        $warnings = [...$warnings, ...Snr::warnings($shots, $snr)];
        $further = [];
        foreach (\array_slice($this->micChannels, 1) as $input) {
            $progress(\sprintf('Analysing the mic on input %d…', $input));
            $mic = $this->analyse(WavReader::read($files['recording'], $input)['samples'], $shots, $starts, $length, $reference, $function, static function (string $line): void {}, null, \sprintf('The mic on input %d in shot %%s', $input), false);
            $warnings = [...$warnings, ...$mic['warnings']];
            $further[] = ['transfers' => $mic['transfers'], 'levels' => $mic['levels'], 'snr' => $mic['snr']];
        }
        $curves = array_filter(array_map(fn (int $input): ?Response => $this->calibrations[$input]['curve'] ?? null, $this->micChannels));
        $set = new TakeSet($shots, $transfers, $levels, $warnings, $files, $noise, $snr, [] === $further ? [] : $this->micChannels, $further, $curves);
        $json = ['seed' => $seed] + $this->describe() + [
            'decay' => $decay,
            'time' => date(\DATE_ATOM),
            'settings' => $settings,
            'memory_peak' => memory_get_peak_usage(true),
        ] + $set->toArray();
        file_put_contents($files['json'], json_encode($json, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));

        return $set;
    }

    /**
     * One mic channel of the recording: per shot its transfer against the excitation, levels and SNR, with the
     * noise of the silent lead.
     *
     * @param list<float>            $recording
     * @param non-empty-list<Shot>   $shots
     * @param list<int>              $starts    sample of every shot's guard in the timeline
     * @param list<float>            $reference
     * @param \Closure(string): void $progress
     * @param string                 $clip      sprintf pattern of the clip warning with the shot label
     * @param bool                   $arrival   whether the first shot's arrival is checked against the timeline
     *
     * @return array{transfers: non-empty-list<Transfer>, levels: non-empty-list<Levels>, snr: list<list<array{hz: float, db: float}>>, noise: list<array{hz: float, db: float}>|null, warnings: list<string>}
     */
    private function analyse(array $recording, array $shots, array $starts, int $length, array $reference, TransferFunction $function, \Closure $progress, ?Live $live, string $clip, bool $arrival): array
    {
        $transfers = $levels = $signal = $warnings = [];
        foreach ($shots as $k => $shot) {
            $measured = \array_slice($recording, $starts[$k] + self::GUARD, $length);
            if (\count($measured) < $length) {
                throw new \RuntimeException(\sprintf('The recording ends before shot %s. Is the capture device right?', $shot->label));
            }
            $progress(\sprintf('Analysing %s…', $shot->label));
            $levels[] = $level = Levels::of($measured);
            if (null !== $clipped = $level->clipWarning(\sprintf($clip, $shot->label))) {
                $warnings[] = $clipped;
            }
            $signal[] = Snr::octaves($measured);
            $transfers[] = $transfer = $function->analyse($reference, $measured, Scale::SAMPLE_RATE);
            $live?->shot($shot->label, $k, $transfer);
            if ($arrival && 0 === $k && ($transfer->lag < 0 || $transfer->lag > self::GUARD / 2)) {
                $warnings[] = \sprintf('Shot %s arrives %d samples after its playback, outside 0 to %d. The shots may overlap, check the recording.', $shot->label, $transfer->lag, self::GUARD / 2);
            }
        }
        $noise = Snr::noise($recording, lag: $transfers[0]->lag);

        return [
            'transfers' => $transfers,
            'levels' => $levels,
            'snr' => null === $noise ? [] : array_map(static fn (array $s): array => Snr::subtract($s, $noise), $signal),
            'noise' => $noise,
            'warnings' => $warnings,
        ];
    }
}
