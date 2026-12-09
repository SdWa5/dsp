<?php

namespace App\Tuning;

use App\Bridge\BridgeClient;
use App\Measurement\Duplex;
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
     * @param array<string, mixed> $config laptop: rig, playback, capture, mic_channel, map (out1 => 1), level, periods,
     *                                     seed. device: rig, capture, mic_channel, mic_map (out5 => 7),
     *                                     reference_input, reference_output, trim, seconds, settle
     */
    public function create(array $config, BridgeClient $bridge, string $directory): Rig
    {
        $trim = (float) ($config['trim'] ?? -20.0);
        if ('device' === ($config['rig'] ?? null) && $trim > 0) {
            throw new \InvalidArgumentException(\sprintf('The trim must not be positive, got %s dB.', $trim));
        }

        return match ($config['rig'] ?? null) {
            'laptop' => new LaptopRig(
                $bridge,
                null === $this->interrupt ? $this->duplex : $this->duplex->interruptible($this->interrupt),
                $directory,
                (string) ($config['playback'] ?? 'default'),
                (string) ($config['capture'] ?? 'default'),
                (int) ($config['mic_channel'] ?? 1),
                self::outputs((array) ($config['map'] ?? ['out1' => 1, 'out2' => 2])),
                (float) ($config['level'] ?? -20.0),
                (int) ($config['periods'] ?? 3),
                (int) ($config['seed'] ?? 1),
            ),
            'device' => new DeviceRig(
                $bridge,
                $this->recorders,
                $directory,
                (string) ($config['capture'] ?? $this->recorders->defaultDevice()),
                (int) ($config['mic_channel'] ?? 1),
                (int) ($config['reference_input'] ?? 6),
                Channel::parse((string) ($config['reference_output'] ?? DeviceRig::REFERENCE_OUTPUT)),
                $trim,
                (int) ($config['seconds'] ?? 6),
                (float) ($config['settle'] ?? 2.0),
                self::outputs((array) ($config['mic_map'] ?? [])),
                $this->interrupt,
            ),
            default => throw new \InvalidArgumentException(\sprintf('Unknown rig "%s", expected laptop or device.', \is_string($config['rig'] ?? null) ? $config['rig'] : '')),
        };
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
            $outputs[Channel::parse((string) $output)] = (int) $number;
        }

        return $outputs;
    }
}
