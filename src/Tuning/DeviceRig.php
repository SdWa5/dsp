<?php

namespace App\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Measurement\Interrupt;
use App\Measurement\Levels;
use App\Measurement\Playback;
use App\Measurement\RecorderFactory;
use App\Measurement\Solo;
use App\Measurement\TestTone;
use App\Measurement\TransferFunction;
use App\Measurement\WavReader;
use App\Protocol\Channel;

/**
 * Measures on the DSP itself: per shot the device's pink test tone plays on the shot's outputs alone (Solo), the
 * reference output keeps playing into a loopback input of the interface, and the mic's input is analysed against
 * it. The loopback gives every shot an absolute time base, so the shots need no shared recording. Every shot puts
 * the device back afterwards (Playback).
 */
final class DeviceRig implements Rig
{
    /** Output that plays into the reference loopback by default; OUT6 feeds the DCX2496 and OUT8 the Achenbach at the event */
    public const REFERENCE_OUTPUT = 'out7';

    /** Seconds at the start of a recording that the analysis leaves out, see MeasureCommand */
    private const SKIP = 0.1;

    /**
     * @param array<int, int> $micMap output channel index => input of the interface that records it, for outputs
     *                                whose way lands on another input than $micChannel
     */
    public function __construct(
        private readonly BridgeClient $bridge,
        private readonly RecorderFactory $recorders,
        private readonly string $directory,
        private readonly string $captureDevice,
        private readonly int $micChannel,
        private readonly int $referenceInput,
        private readonly int $referenceOutput,
        private readonly float $trim = -20.0,
        private readonly int $seconds = 6,
        private readonly float $settle = 2.0,
        private readonly array $micMap = [],
        private readonly ?Interrupt $interrupt = null,
    ) {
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
        $transfers = $levels = $warnings = [];
        $files = ['json' => $json];
        foreach ($shots as $k => $shot) {
            Settle::wait($this->bridge);
            $state = $this->bridge->request('state');
            if (!\is_array($state)) {
                throw new BridgeException('The bridge sent no device state.', 409);
            }
            $solo = Solo::plan($state, $shot->outputs, $this->trim, $this->referenceOutput);
            $warnings = [...$warnings, ...$solo->warnings];
            $mic = $this->micMap[$shot->outputs[0]] ?? $this->micChannel;
            $wav = $this->directory.\sprintf('/%s-%d.wav', $name, $k + 1);
            $files['recording-'.($k + 1)] = $wav;
            $recorder = $this->recorders->create($this->captureDevice, max($mic, $this->referenceInput));
            $progress(\sprintf('Playing %s, recording input %d against input %d…', $shot->label, $mic, $this->referenceInput));
            (new Playback($this->bridge, interrupt: $this->interrupt))->run(
                $solo->setup,
                TestTone::parse('pink', $solo->original->freq),
                $solo->original,
                $solo->restore,
                $this->settle,
                function () use ($recorder, $wav, $live, $mic, $shot, $k): string {
                    $process = $recorder->start($this->seconds, $wav);
                    $started = microtime(true);
                    while ($process->isRunning()) {
                        $live?->tick($wav, $mic, $this->referenceInput, $shot->label, $k, microtime(true) - $started, $this->seconds);
                        usleep(100_000);
                    }
                    $recorder->check($process);

                    return $wav;
                },
            );
            $recording = WavReader::read($wav, $mic);
            $skip = (int) round($recording['rate'] * self::SKIP);
            $measured = \array_slice($recording['samples'], $skip);
            $reference = \array_slice(WavReader::read($wav, $this->referenceInput)['samples'], $skip);
            $levels[] = Levels::of($measured);
            $transfers[] = $transfer = $function->analyse($reference, $measured, $recording['rate']);
            $live?->shot($shot->label, $k, $transfer);
        }
        $set = new TakeSet($shots, $transfers, $levels, array_values(array_unique($warnings)), $files);
        file_put_contents($json, json_encode($this->describe() + ['time' => date(\DATE_ATOM)] + $set->toArray(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));

        return $set;
    }

    public function describe(): array
    {
        return [
            'rig' => 'device',
            'capture' => $this->captureDevice,
            'mic_channel' => $this->micChannel,
            'mic_map' => array_combine(array_map(Channel::name(...), array_keys($this->micMap)), array_values($this->micMap)),
            'reference_input' => $this->referenceInput,
            'reference_output' => Channel::name($this->referenceOutput),
            'trim' => $this->trim,
            'seconds' => $this->seconds,
            'settle' => $this->settle,
        ];
    }
}
