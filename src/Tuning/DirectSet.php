<?php

namespace App\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\HistoryPatch;

/**
 * Writes single settings beside the steps, such as the level of the subs, so that revert() covers them: a running
 * session counts every written path as touched. In the result "now" is read back, and "missing" names the paths the
 * device did not take.
 */
final class DirectSet
{
    /**
     * @param array<string, mixed> $after path => raw value
     *
     * @return array{changes: list<array{path: string, before: mixed, after: mixed, now: mixed}>, missing: list<string>}
     */
    public static function run(BridgeClient $bridge, Tuning $tuning, array $after): array
    {
        // From the device, since the bridge's own copy also holds writes the device never took
        $state = Settle::reread($bridge);
        $changes = HistoryPatch::changes($state, $after);
        if ([] === $changes) {
            return ['changes' => [], 'missing' => []];
        }
        // Builds the frames locally first, so a value out of the device range fails before any write
        HistoryPatch::frames($state, $changes);
        $now = [];
        $tuning->touch(array_column($changes, 'path'), static function () use ($bridge, $changes, &$now): void {
            $bridge->request('history', ['changes' => $changes]);
            $now = Settle::reread($bridge);
        });

        return [
            'changes' => array_map(static fn (array $change): array => $change + ['now' => HistoryPatch::get($now, $change['path'])], $changes),
            'missing' => array_column(HistoryPatch::changes($now, array_column($changes, 'after', 'path')), 'path'),
        ];
    }
}
