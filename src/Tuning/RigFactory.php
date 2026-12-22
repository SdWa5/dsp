<?php

namespace App\Tuning;

use App\AutoEq\AutoEq;
use App\Bridge\BridgeApi;
use App\Bridge\BridgeClient;
use App\Measurement\Calibration;
use App\Measurement\Duplex;
use App\Measurement\Excitation;
use App\Measurement\Interrupt;
use App\Measurement\RecorderFactory;
use App\Protocol\Channel;

/**
 * Builds the rig a take or a tuning session names in its configuration, see describe() of each rig.
 */
final class RigFactory
{
    public function __construct(
        private readonly Duplex $duplex,
        private readonly ?Interrupt $interrupt = null,
        private readonly RecorderFactory $recorders = new RecorderFactory(),
    ) {
    }

    /**
     * Seconds a take of $shots shots records on the rig of $config, for the countdown overlay: the device rig's
     * recording plus settle per shot, null for the laptop rig, whose length depends on its excitation.
     *
     * @param array<string, mixed> $config see create()
     */
    public static function seconds(array $config, int $shots): ?float
    {
        if ('device' !== ($config['rig'] ?? null)) {
            return null;
        }

        return $shots * ((int) ($config['seconds'] ?? 6) + (float) ($config['settle'] ?? 2.0));
    }

    /**
     * @param array<string, mixed> $config laptop: rig, playback, capture, mic_channel or mic_channels (a list, see AutoEq::micChannels()),
     *                                     map (out1 => 1), level, periods, seed (null: a fresh one per take), period (samples).
     *                                     device: rig, capture, mic_channel or mic_channels, mic_map (out5 => 7),
     *                                     reference_input, reference_output, trim, seconds, settle, dsps (DSP 2
     *                                     on: socket, reference_input, reference_output; see DspSet).
     *                                     Both: cal, mic input => calibration file (see Calibration::files())
     */
    public function create(array $config, BridgeApi $bridge, string $directory): Rig
    {
        if ('laptop' === ($config['rig'] ?? null) && !$bridge instanceof BridgeClient) {
            throw new \InvalidArgumentException('The laptop rig plays one DSP only. Drop the further DSPs or use the device rig.');
        }
        $trim = (float) ($config['trim'] ?? -20.0);
        if ('device' === ($config['rig'] ?? null) && $trim > 0) {
            throw new \InvalidArgumentException(\sprintf('The trim must not be positive, got %s dB.', $trim));
        }

        $mics = AutoEq::micChannels($config['mic_channels'] ?? $config['mic_channel'] ?? 1);
        $calibrations = Calibration::files((array) ($config['cal'] ?? []), $mics);

        return match ($config['rig'] ?? null) {
            'laptop' => new LaptopRig(
                $bridge instanceof BridgeClient ? $bridge : throw new \LogicException('Checked above.'),
                null === $this->interrupt ? $this->duplex : $this->duplex->interruptible($this->interrupt),
                $directory,
                (string) ($config['playback'] ?? 'default'),
                (string) ($config['capture'] ?? 'default'),
                $mics,
                self::outputs((array) ($config['map'] ?? ['out1' => 1, 'out2' => 2])),
                (float) ($config['level'] ?? -20.0),
                (int) ($config['periods'] ?? 3),
                isset($config['seed']) ? (int) $config['seed'] : null,
                (int) ($config['period'] ?? Excitation::PERIOD),
                $calibrations,
            ),
            'device' => new DeviceRig(
                $bridge,
                $this->recorders,
                $directory,
                (string) ($config['capture'] ?? $this->recorders->defaultDevice()),
                $mics,
                (int) ($config['reference_input'] ?? 6),
                Channel::parse((string) ($config['reference_output'] ?? DeviceRig::REFERENCE_OUTPUT)),
                $trim,
                (int) ($config['seconds'] ?? 6),
                (float) ($config['settle'] ?? 2.0),
                self::outputs((array) ($config['mic_map'] ?? [])),
                $this->interrupt,
                self::references((array) ($config['dsps'] ?? [])),
                $calibrations,
            ),
            default => throw new \InvalidArgumentException(\sprintf('Unknown rig "%s", expected laptop or device.', \is_string($config['rig'] ?? null) ? $config['rig'] : '')),
        };
    }

    /**
     * Further DSPs as written for --dsp: "<socket>,<reference input>[,<reference output>]" or "dcx:<port>[,<id>]", see
     * DspSet::fromRig().
     *
     * @param list<string> $values
     *
     * @return list<array{socket: string, reference_input: int, reference_output: string}|array{dcx: string, id: int}>
     */
    public static function dsps(array $values): array
    {
        $dsps = [];
        foreach ($values as $value) {
            $parts = array_map('trim', explode(',', $value));
            if (str_starts_with($parts[0], 'dcx:') && \strlen($parts[0]) > 4 && \count($parts) <= 2 && ctype_digit($parts[1] ?? '0')) {
                $dsps[] = ['dcx' => substr($parts[0], 4), 'id' => (int) ($parts[1] ?? 0)];
                continue;
            }
            if (\count($parts) < 2 || \count($parts) > 3 || '' === $parts[0] || !ctype_digit($parts[1])) {
                throw new \InvalidArgumentException(\sprintf('--dsp takes <socket>,<reference input>[,<reference output>], e.g. var/bridge-rack2.sock,8,out7, got "%s".', $value));
            }
            $dsps[] = [
                'socket' => $parts[0],
                'reference_input' => (int) $parts[1],
                'reference_output' => Channel::name(Channel::parse($parts[2] ?? DeviceRig::REFERENCE_OUTPUT)),
            ];
        }

        return $dsps;
    }

    /**
     * @param array<mixed> $map output name => channel or input number
     *
     * @return array<int, int>
     */
    private static function outputs(array $map): array
    {
        $outputs = [];
        foreach ($map as $output => $number) {
            $outputs[Dsp::parse((string) $output)] = (int) $number;
        }

        return $outputs;
    }

    /**
     * @param array<mixed> $dsps the rig's further DSPs, DSP 2 first; a DCX2496 has no reference loopback
     *
     * @return array<int, array{int, int}> DSP number => reference input of the interface and reference output
     */
    private static function references(array $dsps): array
    {
        $references = [];
        foreach (array_values($dsps) as $n => $dsp) {
            $dsp = (array) $dsp;
            if (isset($dsp['dcx'])) {
                continue;
            }
            $references[$n + 2] = [
                (int) ($dsp['reference_input'] ?? throw new \InvalidArgumentException(\sprintf('DSP %d names no reference_input.', $n + 2))),
                Channel::parse((string) ($dsp['reference_output'] ?? DeviceRig::REFERENCE_OUTPUT)),
            ];
        }

        return $references;
    }
}
