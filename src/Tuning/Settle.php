<?php

namespace App\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;

/**
 * Waits until the bridge has sent every queued write and finished a resync, so that its state holds what was
 * written just before.
 */
final class Settle
{
    /**
     * @return array<string, mixed> the last status
     */
    public static function wait(BridgeClient $bridge, float $timeout = 15.0): array
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            $status = $bridge->request('status');
            if (!\is_array($status)) {
                throw new BridgeException('The bridge sent no status.', 502);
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
}
