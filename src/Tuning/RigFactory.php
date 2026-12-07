<?php

namespace App\Tuning;

use App\Bridge\BridgeClient;
use App\Measurement\Duplex;
use App\Measurement\Interrupt;
use App\Protocol\Channel;

/**
 * Builds the rig a take or a tuning session names in its configuration, see describe() of each rig.
 */
final class RigFactory
{
    public function __construct(
        private readonly Duplex $duplex,
        private readonly ?Interrupt $interrupt = null,
    ) {
    }

    /**
     * @param array<string, mixed> $config rig, playback, capture, mic_channel, map (out1 => 1), level, periods, seed
     */
    public function create(array $config, BridgeClient $bridge, string $directory): Rig
    {
        if ('laptop' !== ($config['rig'] ?? null)) {
            throw new \InvalidArgumentException(\sprintf('Unknown rig "%s", expected laptop.', \is_string($config['rig'] ?? null) ? $config['rig'] : ''));
        }
        $map = [];
        foreach ((array) ($config['map'] ?? ['out1' => 1, 'out2' => 2]) as $output => $channel) {
            $map[Channel::parse((string) $output)] = (int) $channel;
        }

        return new LaptopRig(
            $bridge,
            null === $this->interrupt ? $this->duplex : $this->duplex->interruptible($this->interrupt),
            $directory,
            (string) ($config['playback'] ?? 'default'),
            (string) ($config['capture'] ?? 'default'),
            (int) ($config['mic_channel'] ?? 1),
            $map,
            (float) ($config['level'] ?? -20.0),
            (int) ($config['periods'] ?? 3),
            (int) ($config['seed'] ?? 1),
        );
    }
}
