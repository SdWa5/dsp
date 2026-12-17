<?php

namespace App\Tuning;

use App\Bridge\BridgeApi;
use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Measurement\Fade;
use App\Measurement\Interrupt;
use App\Measurement\Levels;
use App\Measurement\Playback;
use App\Measurement\RecorderFactory;
use App\Measurement\Response;
use App\Measurement\Solo;
use App\Measurement\TakeFile;
use App\Measurement\TestTone;
use App\Measurement\TransferFunction;
use App\Measurement\WavReader;
use App\Protocol\Channel;

/**
 * Measures on the DSP itself: per shot the device's pink test tone plays on the shot's outputs alone (Solo), the
 * reference output keeps playing into a loopback input of the interface, and the mic's input is analysed against
 * it. The loopback gives every shot an absolute time base, so the shots need no shared recording. Every shot puts
 * the device back afterwards (Playback).
 *
 * With several DSPs (DspSet) every DSP plays its own test tone and has its own reference loopback, so a shot
 * stays on one DSP and is analysed against that DSP's reference input.
 *
 * With several mic inputs every shot records them all at once and analyses each against the one reference, see
 * TakeSet. An output in the mic map records its mapped input alone; a take with such a shot uses one mic per shot.
 * A mic or mapped input on a reference input of any DSP is refused, because it would analyse the loopback against
 * itself.
 */
final class DeviceRig implements Rig
{
    /** Output that plays into the reference loopback by default; OUT6 feeds the DCX2496 and OUT8 the Achenbach at the event */
    public const REFERENCE_OUTPUT = 'out7';

    /** Seconds at the start of a recording that the analysis leaves out, see MeasureCommand */
    private const SKIP = 0.1;

    /**
     * @param non-empty-list<int>                              $micChannels  the inputs of the interface with a mic, first mic first
     * @param array<int, int>                                  $micMap       output channel index => input of the interface that records it, for outputs
     *                                                                       whose way lands on another input than the mics, by Dsp index
     * @param array<int, array{int, int}>                      $references   DSP number from 2 => its reference input and reference output
     * @param array<int, array{file: string, curve: Response}> $calibrations mic input => its calibration, see
     *                                                                       Calibration::files(); a take with
     *                                                                       --mic-map shots leaves them out
     */
    public function __construct(
        private readonly BridgeApi $bridge,
        private readonly RecorderFactory $recorders,
        private readonly string $directory,
        private readonly string $captureDevice,
        private readonly array $micChannels,
        private readonly int $referenceInput,
        private readonly int $referenceOutput,
        private readonly float $trim = -20.0,
        private readonly int $seconds = 6,
        private readonly float $settle = 2.0,
        private readonly array $micMap = [],
        private readonly ?Interrupt $interrupt = null,
        private readonly array $references = [],
        private readonly array $calibrations = [],
    ) {
        $loopbacks = [$referenceInput, ...array_column($references, 0)];
        foreach ([...$micChannels, ...array_values($micMap)] as $input) {
            if (\in_array($input, $loopbacks, true)) {
                throw new \InvalidArgumentException(\sprintf('Input %d records a reference loopback, so it cannot record a mic.', $input));
            }
        }
    }

    public function take(array $shots, string $name, ?\Closure $progress = null, ?Live $live = null): TakeSet
    {
        $progress ??= static function (string $line): void {};
        $json = $this->directory.'/'.$name.'.json';
        if (file_exists($json)) {
            throw new \RuntimeException(\sprintf('%s exists already. Choose another name.', $json));
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $this->directory));
        }
        $function = new TransferFunction();
        $transfers = $levels = $warnings = $states = [];
        $files = ['json' => $json];
        $mapped = array_values(array_filter(array_map(fn (Shot $shot): ?int => $this->micMap[$shot->outputs[0]] ?? null, $shots), 'is_int'));
        $inputs = [] === $mapped ? $this->micChannels : [$this->micChannels[0]];
        if ([] !== $mapped && \count($this->micChannels) > 1) {
            $warnings[] = \sprintf('A shot plays an output of --mic-map, so this take records one mic per shot instead of inputs %s.', implode(', ', $this->micChannels));
            $progress($warnings[0]);
        }
        $byMic = [];
        foreach ($shots as $k => $shot) {
            [$bridge, $outputs, $referenceInput, $referenceOutput] = $this->dsp($shot);
            $mics = [] === $mapped ? $inputs : [$this->micMap[$shot->outputs[0]] ?? $inputs[0]];
            $mic = $mics[0];
            $wav = $this->directory.\sprintf('/%s-%d.wav', $name, $k + 1);
            $files['recording-'.($k + 1)] = $wav;
            $playback = new Playback($bridge, interrupt: $this->interrupt, quiet: Playback::QUIET);
            // The state to restore is read under the lock, so it never holds the mutes of another take
            $state = $playback->exclusive(function () use ($bridge, $playback, $outputs, $referenceInput, $referenceOutput, $mics, $mic, $wav, $json, $live, $shot, $k, $progress, &$warnings): array {
                self::claim($json, $wav);
                Settle::wait($bridge);
                $state = $bridge->request('state');
                if (!\is_array($state)) {
                    throw new BridgeException('The bridge sent no device state.', 409);
                }
                $solo = Solo::plan($state, $outputs, $this->trim, $referenceOutput);
                $warnings = [...$warnings, ...$solo->warnings];
                $recorder = $this->recorders->create($this->captureDevice, max([...$mics, $referenceInput]), $mics, $referenceInput);
                $progress(\sprintf('Playing %s, recording input%s %s against input %d…', $shot->label, 1 === \count($mics) ? '' : 's', implode(', ', $mics), $referenceInput));
                $playback->run(
                    $solo->setup,
                    TestTone::parse('pink', $solo->original->freq),
                    $solo->original,
                    $solo->restore,
                    $this->settle,
                    function () use ($recorder, $wav, $live, $mic, $shot, $k, $referenceInput): string {
                        $process = $recorder->start($this->seconds, $wav);
                        $started = microtime(true);
                        while ($process->isRunning()) {
                            $live?->tick($wav, $mic, $referenceInput, $shot->label, $k, microtime(true) - $started, $this->seconds);
                            usleep(100_000);
                        }
                        $recorder->check($process);

                        return $wav;
                    },
                    $solo->fade(Fade::SECONDS),
                );

                return $state;
            });
            $states[$shot->label] = $state;
            $reference = null;
            $analysed = [];
            foreach ($mics as $input) {
                $recording = WavReader::read($wav, $input);
                $skip = (int) round($recording['rate'] * self::SKIP);
                $measured = \array_slice($recording['samples'], $skip);
                $reference ??= \array_slice(WavReader::read($wav, $referenceInput)['samples'], $skip);
                $level = Levels::of($measured);
                if (null !== $clipped = $level->clipWarning(\sprintf('Mic input %d, shot %s,', $input, $shot->label))) {
                    $warnings[] = $clipped;
                }
                $analysed[] = [$level, $function->analyse($reference, $measured, $recording['rate'])];
            }
            [$levels[], $transfers[]] = $analysed[0];
            $live?->shot($shot->label, $k, $analysed[0][1]);
            foreach (\array_slice($analysed, 1) as $m => $pair) {
                $byMic[$m][] = $pair;
            }
        }
        $further = [];
        foreach ($byMic as $pairs) {
            $further[] = ['transfers' => array_column($pairs, 1), 'levels' => array_column($pairs, 0), 'snr' => []];
        }
        $curves = [] === $mapped ? array_filter(array_map(fn (int $input): ?Response => $this->calibrations[$input]['curve'] ?? null, $inputs)) : [];
        if ([] !== $mapped && [] !== $this->calibrations) {
            $warnings[] = 'A shot plays an output of --mic-map, so this take leaves the mic calibrations out.';
        }
        $set = new TakeSet($shots, $transfers, $levels, array_values(array_unique($warnings)), $files, inputs: [] === $further ? [] : $inputs, mics: $further, calibrations: $curves);
        file_put_contents($json, json_encode($this->describe() + ['time' => date(\DATE_ATOM), 'states' => $states] + $set->toArray(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));

        return $set;
    }

    public function describe(): array
    {
        return [
            'rig' => 'device',
            'capture' => $this->captureDevice,
            'mic_channel' => $this->micChannels[0],
        ] + (1 === \count($this->micChannels) ? [] : ['mic_channels' => $this->micChannels]) + [
            'mic_map' => array_combine(array_map(Dsp::name(...), array_keys($this->micMap)), array_values($this->micMap)),
            'reference_input' => $this->referenceInput,
            'reference_output' => Channel::name($this->referenceOutput),
            'trim' => $this->trim,
            'seconds' => $this->seconds,
            'settle' => $this->settle,
        ] + ([] === $this->references ? [] : ['dsps' => array_map(
            static fn (array $reference): array => ['reference_input' => $reference[0], 'reference_output' => Channel::name($reference[1])],
            array_values($this->references),
        )]) + ([] === $this->calibrations ? [] : ['cal' => array_map(static fn (array $c): string => $c['file'], $this->calibrations)]);
    }

    /**
     * Under the measurement lock: refuses a name another take has finished meanwhile and keeps what a failed one left.
     */
    private static function claim(string $json, string $wav): void
    {
        if (file_exists($json)) {
            throw new \RuntimeException(\sprintf('%s exists already. Choose another name.', $json));
        }
        TakeFile::setAside($wav, 'failed');
    }

    /**
     * The bridge, the outputs on it, and the reference input and output of the one DSP a shot plays on.
     *
     * @return array{BridgeClient, non-empty-list<int>, int, int}
     */
    private function dsp(Shot $shot): array
    {
        $dsps = array_values(array_unique(array_map(Dsp::dsp(...), $shot->outputs)));
        if (1 !== \count($dsps)) {
            throw new \InvalidArgumentException(\sprintf('%s plays on several DSPs, whose test tones do not add up coherently. Measure each DSP in a shot of its own.', $shot->label));
        }
        $dsp = $dsps[0];
        $bridge = match (true) {
            $this->bridge instanceof DspSet => $this->bridge->device($dsp) instanceof BridgeClient ? $this->bridge->device($dsp)
                : throw new \InvalidArgumentException(\sprintf('DSP %d has no test tone (a DCX2496). Measure its outputs through the DSP that feeds it.', $dsp)),
            $this->bridge instanceof BridgeClient && 1 === $dsp => $this->bridge,
            default => throw new \InvalidArgumentException(\sprintf('The session has no DSP %d.', $dsp)),
        };
        [$input, $output] = 1 === $dsp ? [$this->referenceInput, $this->referenceOutput]
            : ($this->references[$dsp] ?? throw new \InvalidArgumentException(\sprintf('DSP %d has no reference loopback configured.', $dsp)));

        return [$bridge, array_map(Dsp::channel(...), $shot->outputs), $input, $output];
    }
}
