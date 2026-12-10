<?php

namespace App\Bridge;

/**
 * Something that answers bridge requests: one bridge over its socket (BridgeClient) or several DSPs behind one
 * merged state (App\Tuning\DspSet).
 */
interface BridgeApi
{
    /**
     * Sends one request and returns its result.
     *
     * @param array<string, mixed> $params
     */
    public function request(string $op, array $params = []): mixed;
}
