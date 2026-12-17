<?php

namespace App\Tuning;

use App\Bridge\BridgeApi;
use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Dcx\Dcx;
use App\Dcx\DcxBridge;
use App\Dcx\DcxState;
use App\Dcx\TtyPort;

/**
 * Several DSPs, one bridge each, behind one merged state, so a tuning session covers the outputs of all of them.
 * DSP n's output k sits at "outputs.(n - 1) * 16 + k" of the merged state (see Dsp), everything else is DSP 1's.
 * "history" splits its changes by output path onto the bridges, "status" waits for all of them, "refresh" goes
 * to all, any other request to DSP 1. "history" writes DSP after DSP and undoes the written ones when a later DSP
 * refuses.
 *
 * A DCX2496 joins as a DcxBridge, which answers state, status, history and refresh the same way.
 */
final class DspSet implements BridgeApi
{
    /**
     * @param non-empty-list<BridgeApi> $bridges DSP 1 first
     */
    public function __construct(private readonly array $bridges)
    {
        if (\count($bridges) > Dsp::MAX) {
            throw new \InvalidArgumentException(\sprintf('A session takes at most %d DSPs, got %d.', Dsp::MAX, \count($bridges)));
        }
    }

    /**
     * The bridge a session's rig names: $primary alone, or a DspSet when the rig lists further DSPs under "dsps",
     * each with its "socket", or a DCX2496 with its serial port under "dcx" and its device "id" (default 0).
     *
     * @param array<string, mixed> $rig
     */
    public static function fromRig(BridgeClient $primary, array $rig): BridgeClient|self
    {
        $dsps = $rig['dsps'] ?? [];
        if (!\is_array($dsps) || [] === $dsps) {
            return $primary;
        }
        $bridges = [$primary];
        foreach (array_values($dsps) as $n => $dsp) {
            if (\is_array($dsp) && \is_string($dsp['dcx'] ?? null) && '' !== $dsp['dcx']) {
                $bridges[] = new DcxBridge(new Dcx(new TtyPort($dsp['dcx'], TtyPort::lockDirectory()), (int) ($dsp['id'] ?? 0)));
                continue;
            }
            $socket = \is_array($dsp) ? ($dsp['socket'] ?? null) : null;
            if (!\is_string($socket) || '' === $socket) {
                throw new \InvalidArgumentException(\sprintf('DSP %d names no bridge socket.', $n + 2));
            }
            $bridges[] = new BridgeClient($socket);
        }

        return new self($bridges);
    }

    /**
     * The bridge of the 1-based DSP $dsp.
     */
    public function device(int $dsp): BridgeApi
    {
        return $this->bridges[$dsp - 1] ?? throw new \InvalidArgumentException(\sprintf('The session has no DSP %d.', $dsp));
    }

    public function count(): int
    {
        return \count($this->bridges);
    }

    /**
     * Reverts the merged paths that land on a DCX2496 natively, from its per-DSP backup that $backup loads by
     * 1-based DSP, because the 8x8 schema of its state loses values. Returns the paths left for the generic
     * revert and the native changes, their paths such as "dsp2:out1.gain".
     *
     * @param list<string>            $paths
     * @param \Closure(int): DcxState $backup
     *
     * @return array{rest: list<string>, native: list<array{path: string, before: mixed, after: mixed}>}
     */
    public function revertNative(array $paths, \Closure $backup): array
    {
        $rest = $byDsp = [];
        foreach ($paths as $path) {
            [$n, $own] = self::route($path);
            if ($this->device($n + 1) instanceof DcxBridge) {
                $byDsp[$n + 1][] = $own;
            } else {
                $rest[] = $path;
            }
        }
        $native = [];
        foreach ($byDsp as $dsp => $own) {
            $bridge = $this->device($dsp);
            \assert($bridge instanceof DcxBridge);
            Settle::wait($bridge);
            foreach ($bridge->revert($backup($dsp), $own) as $change) {
                $native[] = ['path' => 'dsp'.$dsp.':'.$change['path']] + $change;
            }
        }

        return ['rest' => $rest, 'native' => $native];
    }

    public function request(string $op, array $params = []): mixed
    {
        return match ($op) {
            'state' => $this->state(),
            'status' => $this->status(),
            'history' => $this->history($params),
            'refresh' => array_map(static fn (BridgeApi $bridge): mixed => $bridge->request('refresh', $params), $this->bridges),
            default => $this->bridges[0]->request($op, $params),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $merged = [];
        foreach ($this->bridges as $n => $bridge) {
            $state = $bridge->request('state');
            if (!\is_array($state) || !\is_array($state['outputs'] ?? null)) {
                throw new BridgeException(\sprintf('The bridge of DSP %d sent no device state.', $n + 1), 409);
            }
            if (0 === $n) {
                $merged = $state;
                continue;
            }
            foreach (array_values($state['outputs']) as $k => $output) {
                $merged['outputs'][$n * Dsp::STRIDE + $k] = $output;
            }
        }

        return $merged;
    }

    /**
     * DSP 1's status with the queues of all DSPs added up, the first resync of any and connected only when all are.
     *
     * @return array<string, mixed>
     */
    private function status(): array
    {
        $merged = [];
        foreach ($this->bridges as $n => $bridge) {
            $status = $bridge->request('status');
            if (!\is_array($status)) {
                throw new BridgeException(\sprintf('The bridge of DSP %d sent no status.', $n + 1), 502);
            }
            if (0 === $n) {
                $merged = $status;
                continue;
            }
            $merged['queued'] = (int) ($merged['queued'] ?? 0) + (int) ($status['queued'] ?? 0);
            $merged['resync'] ??= $status['resync'] ?? null;
            if (false === ($status['connected'] ?? null)) {
                $merged['connected'] = false;
            }
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<mixed> the answer of every DSP that got changes
     */
    private function history(array $params): array
    {
        if (isset($params['guards']) || isset($params['riders'])) {
            throw new \InvalidArgumentException('Several DSPs take plain changes only, no guards or riders.');
        }
        $split = [];
        foreach ((array) ($params['changes'] ?? []) as $change) {
            if (!\is_array($change) || !\is_string($change['path'] ?? null)) {
                throw new \InvalidArgumentException('A change needs a path.');
            }
            [$n, $change['path']] = self::route($change['path']);
            $split[$n][] = $change;
        }
        $answers = [];
        $applied = [];
        foreach ($split as $n => $changes) {
            try {
                $answers[] = $this->device($n + 1)->request('history', ['changes' => $changes]);
            } catch (BridgeException $e) {
                $this->rollBack($applied, $e);
            }
            $applied[$n] = $changes;
        }

        return $answers;
    }

    /**
     * Undoes the changes already written to earlier DSPs, newest first, then rethrows the refusal.
     *
     * @param array<int, list<array<string, mixed>>> $applied
     */
    private function rollBack(array $applied, BridgeException $e): never
    {
        $kept = [];
        foreach (array_reverse($applied, true) as $m => $done) {
            try {
                Settle::wait($this->device($m + 1));
                $this->device($m + 1)->request('history', ['changes' => array_map(self::inverse(...), $done)]);
            } catch (BridgeException) {
                $kept[] = sprintf('DSP %d kept %s', $m + 1, implode(', ', array_column($done, 'path')));
            }
        }
        if ([] === $kept) {
            throw $e;
        }

        throw new BridgeException(sprintf('%s Rolling back failed: %s. Restore by hand from the per-DSP backup.', $e->getMessage(), implode('; ', $kept)), 500, $e);
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private static function inverse(array $change): array
    {
        return ['before' => $change['after'] ?? null, 'after' => $change['before'] ?? null] + $change;
    }

    /**
     * The 0-based DSP and its own path of a merged-state path.
     *
     * @return array{int, string}
     */
    public static function route(string $path): array
    {
        if (!preg_match('/^outputs\.(\d+)(\..*)?$/', $path, $m)) {
            return [0, $path];
        }
        $index = (int) $m[1];

        return [intdiv($index, Dsp::STRIDE), 'outputs.'.($index % Dsp::STRIDE).($m[2] ?? '')];
    }
}
