<?php

namespace App\Tuning;

use App\Bridge\BridgeApi;
use App\Bridge\BridgeException;

/**
 * Waits until the bridge has sent every queued write and finished a resync, so that its state holds what was
 * written just before. A lost device empties the queue of its bridge, which is no settling, so it throws.
 */
final class Settle
{
    /**
     * @return array<string, mixed> the last status
     */
    public static function wait(BridgeApi $bridge, float $timeout = 15.0): array
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            $status = $bridge->request('status');
            if (!\is_array($status)) {
                throw new BridgeException('The bridge sent no status.', 502);
            }
            if (false === ($status['connected'] ?? null)) {
                throw new BridgeException('The device is not connected, so its last writes may be missing. Check its settings once it is back.', 409);
            }
            if (0 === ($status['queued'] ?? null) && null === ($status['resync'] ?? null)) {
                return $status;
            }
            if (microtime(true) >= $deadline) {
                throw new BridgeException(\sprintf('The bridge did not finish its writes within %s s.', $timeout), 504);
            }
            usleep(50_000);
        }
    }

    /**
     * Waits for the writes, makes the bridge read the device again and returns that state, so a write the device
     * never took shows.
     *
     * @return array<string, mixed>
     */
    public static function reread(BridgeApi $bridge): array
    {
        self::wait($bridge);
        $bridge->request('refresh');
        self::wait($bridge, 60.0);
        $state = $bridge->request('state');

        return \is_array($state) ? $state : throw new BridgeException('The bridge sent no device state.', 409);
    }
}
