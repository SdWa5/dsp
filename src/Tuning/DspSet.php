<?php

namespace App\Tuning;

use App\Bridge\BridgeApi;
use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;

/**
 * Several DSPs, one bridge each, behind one merged state, so a tuning session covers the outputs of all of them.
 * DSP n's output k sits at "outputs.(n - 1) * 16 + k" of the merged state (see Dsp), everything else is DSP 1's.
 * "history" splits its changes by output path onto the bridges, "status" waits for all of them, "refresh" goes
 * to all, any other request to DSP 1.
 *
 * A DCX2496 joins later as a further BridgeApi backend that answers state, status, history and refresh the same way.
 */
final class DspSet implements BridgeApi
{
    /**
     * @param non-empty-list<BridgeClient> $bridges DSP 1 first
     */
    public function __construct(private readonly array $bridges)
    {
        if (\count($bridges) > Dsp::MAX) {
            throw new \InvalidArgumentException(\sprintf('A session takes at most %d DSPs, got %d.', Dsp::MAX, \count($bridges)));
        }
    }

    /**
     * The bridge a session's rig names: $primary alone, or a DspSet when the rig lists further DSPs under "dsps",
     * each with its "socket".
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
    public function device(int $dsp): BridgeClient
    {
        return $this->bridges[$dsp - 1] ?? throw new \InvalidArgumentException(\sprintf('The session has no DSP %d.', $dsp));
    }

    public function count(): int
    {
        return \count($this->bridges);
    }

    public function request(string $op, array $params = []): mixed
    {
        return match ($op) {
            'state' => $this->state(),
            'status' => $this->status(),
            'history' => $this->history($params),
            'refresh' => array_map(static fn (BridgeClient $bridge): mixed => $bridge->request('refresh', $params), $this->bridges),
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
     * DSP 1's status with the queues of all DSPs added up and the first resync of any.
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
        $split = [];
        foreach ((array) ($params['changes'] ?? []) as $change) {
            if (!\is_array($change) || !\is_string($change['path'] ?? null)) {
                throw new \InvalidArgumentException('A change needs a path.');
            }
            [$n, $change['path']] = self::route($change['path']);
            $split[$n][] = $change;
        }
        $answers = [];
        foreach ($split as $n => $changes) {
            $answers[] = $this->device($n + 1)->request('history', ['changes' => $changes] + $params);
        }

        return $answers;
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
