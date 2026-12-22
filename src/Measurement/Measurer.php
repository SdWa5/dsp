<?php

namespace App\Measurement;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Protocol\Channel;

/**
 * One take of a MeasurePlan and its analysis, for sdwa5-dsp:measure and the editor. It prints nothing.
 */
final readonly class Measurer
{
    /**
     * Seconds at the start of a recording that the analysis leaves out. The UMC1820 sometimes starts a capture
     * with a click of a few milliseconds on a line input, up to -16 dBFS on an input that is silent afterwards.
     */
    private const SKIP = 0.1;

    public function __construct(private RecorderFactory $recorders = new RecorderFactory())
    {
    }

    /**
     * Plays and records into $wav and puts the device back, see Playback::run(). The measurement lock is held from the
     * first read of the device on, so that a take that is just ending cannot leave its solo in the state this one
     * restores.
     *
     * @param Playback                              $playback of $bridge
     * @param (\Closure(Solo, TestTone): void)|null $planned  called before anything plays
     *
     * @return array<string, mixed> what the JSON keeps about the take, with the device before it as "state"
     */
    public function take(Playback $playback, BridgeClient $bridge, MeasurePlan $plan, string $wav, ?\Closure $planned = null): array
    {
        return $playback->exclusive(function () use ($playback, $bridge, $plan, $wav, $planned): array {
            $state = $bridge->request('state');
            if (!\is_array($state)) {
                throw new BridgeException('The bridge sent no device state.', 409);
            }
            $solo = Solo::plan($state, $plan->outputs, $plan->trim, $plan->reference);
            $tone = TestTone::parse($plan->signal, $solo->original->freq);
            if (null !== $planned) {
                $planned($solo, $tone);
            }
            $recorder = $this->recorders->create($plan->device, max($plan->channels), $plan->mics(), $plan->referenceInput);
            $playback->run($solo->setup, $tone, $solo->original, $solo->restore, $plan->settle, static fn (): string => $recorder->record($plan->seconds, $wav), $solo->fade($plan->fade));

            return [
                'time' => date(\DATE_ATOM),
                'device' => $plan->device,
                'signal' => $tone->label(),
                'played' => array_map(Channel::label(...), $solo->played),
                'reference' => null === $solo->reference ? null : Channel::label($solo->reference),
                'solo' => $solo->solo,
                'gains' => array_combine(array_map(Channel::label(...), array_keys($solo->gains)), array_values($solo->gains)),
                'notes' => $solo->notes,
                'warnings' => $solo->warnings,
                'seconds' => $plan->seconds,
                'settle' => $plan->settle,
                'fade' => $plan->fade,
                'state' => $state,
            ];
        });
    }

    /**
     * Levels and bands of every channel and, with a reference input, the transfer function of every mic against it.
     * A reference the analysis refuses, for example because it clips, gives a warning and no transfers, so that the
     * levels and the bands still count. One mic at a time, because a channel of a long take fills tens of megabytes.
     *
     * @param array<int, array{file: string, curve: Response}> $calibrations
     *
     * @return array{analysis: array<int, array{levels: Levels, bands: list<array{hz: float, label: string, db: float}>}>, transfers: array<int, Transfer>, warning: string|null}
     */
    public function analyse(string $wav, MeasurePlan $plan, array $calibrations): array
    {
        $spectrum = new Spectrum(65536);
        $function = new TransferFunction();
        $input = $plan->referenceInput;
        $reference = null === $input ? null : self::samples($wav, $input);
        $analysis = $transfers = [];
        $warning = null;
        foreach ($plan->channels as $channel) {
            $recording = $channel === $input && null !== $reference ? $reference : self::samples($wav, $channel);
            $bands = $spectrum->bands($recording['samples'], $recording['rate']);
            if (isset($calibrations[$channel])) {
                $curve = $calibrations[$channel]['curve'];
                $bands = array_map(static fn (array $band): array => ['db' => $band['db'] <= Levels::FLOOR ? $band['db'] : $band['db'] - $curve->at($band['hz'])] + $band, $bands);
            }
            $analysis[$channel] = ['levels' => Levels::of($recording['samples']), 'bands' => $bands];
            if (null !== $reference && $channel !== $input && null === $warning) {
                try {
                    $transfers[$channel] = $function->analyse($reference['samples'], $recording['samples'], $recording['rate']);
                } catch (\InvalidArgumentException|\LengthException $e) {
                    $warning = \sprintf('No transfer function against input %d. %s', $input, $e->getMessage());
                    $transfers = [];
                }
            }
            unset($recording);
        }

        return ['analysis' => $analysis, 'transfers' => $transfers, 'warning' => $warning];
    }

    /**
     * The content of a take's JSON file.
     *
     * @param array<string, mixed>                                                                                                                                               $meta         of take(), empty for a stored recording
     * @param array{analysis: array<int, array{levels: Levels, bands: list<array{hz: float, label: string, db: float}>}>, transfers: array<int, Transfer>, warning: string|null} $result       of analyse()
     * @param array<int, array{file: string, curve: Response}>                                                                                                                   $calibrations
     *
     * @return array<string, mixed>
     */
    public static function json(string $wav, array $meta, array $result, array $calibrations, ?int $relative, ?int $referenceInput): array
    {
        $channels = [];
        foreach ($result['analysis'] as $channel => $a) {
            $channels[(string) $channel] = [
                'levels' => $a['levels']->toArray(),
                'calibration' => $calibrations[$channel]['file'] ?? null,
                'bands' => array_map(static fn (array $band): array => ['hz' => round($band['hz'], 1), 'label' => $band['label'], 'db' => round($band['db'], 2)], $a['bands']),
                'transfer' => isset($result['transfers'][$channel]) ? $result['transfers'][$channel]->toArray() : null,
            ];
        }

        return ['wav' => $wav] + $meta + ['relative' => $relative, 'reference_input' => $referenceInput, 'channels' => $channels];
    }

    /**
     * One channel without its first SKIP seconds. The whole channel is gone when this returns.
     *
     * @return array{samples: list<float>, rate: int}
     */
    private static function samples(string $wav, int $channel): array
    {
        $recording = WavReader::read($wav, $channel);

        return ['samples' => \array_slice($recording['samples'], (int) round($recording['rate'] * self::SKIP)), 'rate' => $recording['rate']];
    }
}
