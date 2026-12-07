<?php

namespace App\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Bridge\HistoryPatch;
use App\Model\Device;
use App\Protocol\Channel;

/**
 * The tuning steps on a session: take, propose, apply, verify, revert.
 *
 * start() saves the whole state as a preset file (the format of /api/download), so the editor can restore it by
 * hand. Every write goes through the bridge's guarded history op: apply sends the changes of the proposal with
 * the values they were proposed against, so a setting changed since then is refused with a 409 instead of being
 * overwritten. revert() puts every touched path back to its backup value.
 */
final class Tuning
{
    public const SESSION = 'session.json';
    /** The longest delay of an output, 680 ms */
    public const MAX_DELAY = 32640;

    public function __construct(
        private readonly BridgeClient $bridge,
        private readonly string $directory,
        private readonly RigFactory $rigs,
    ) {
    }

    public function session(): ?Session
    {
        $data = json_decode((string) @file_get_contents($this->path(self::SESSION)), true);

        return \is_array($data) ? Session::fromArray($data) : null;
    }

    /**
     * @param array<string, mixed>               $rig
     * @param array<string, non-empty-list<int>> $groups
     */
    public function start(array $rig, array $groups): Session
    {
        $old = $this->session();
        if (null !== $old && [] !== $old->touched) {
            throw new BridgeException('The running session changed settings. Revert or discard it first.', 409);
        }
        $this->rigs->create($rig, $this->bridge, $this->directory);
        $state = $this->bridge->request('state');
        $status = $this->bridge->request('status');
        if (!\is_array($state)) {
            throw new BridgeException('The bridge sent no device state.', 409);
        }
        $id = date('Ymd-His');
        $backup = $this->path('backup-'.$id.'.json');
        $preset = ['format' => Device::FILE_FORMAT, 'version' => Device::FILE_VERSION, 'device' => $state, 'riders' => \is_array($status) && \is_array($status['riders'] ?? null) ? $status['riders'] : []];
        self::write($backup, $preset);
        $session = new Session($id, $rig, $groups, $backup);
        $this->save($session);

        return $session;
    }

    public function discard(): void
    {
        @unlink($this->path(self::SESSION));
    }

    /**
     * Step 1: every output of every group alone.
     *
     * @param array<string, 'low'|'high'> $expect
     *
     * @return array{set: TakeSet, rows: list<array<string, mixed>>}
     */
    public function check(array $expect = [], ?\Closure $progress = null): array
    {
        $session = $this->require();
        $shots = [];
        foreach (array_unique(array_merge(...array_values($session->groups))) as $ch) {
            $shots[] = new Shot(Channel::label($ch), [$ch]);
        }
        if ([] === $shots) {
            throw new \RuntimeException('The session has no outputs.');
        }
        $set = $this->take($session, 'check', $shots, $progress);

        return ['set' => $set, 'rows' => Check::report($set, $expect)];
    }

    /**
     * Step 5: group B's delay and polarity against group A, as a proposal.
     *
     * @return array<string, mixed> the proposal
     */
    public function align(string $groupA, string $groupB, ?\Closure $progress = null): array
    {
        $session = $this->require();
        [$a, $b] = [$session->group($groupA), $session->group($groupB)];
        $set = $this->take($session, 'align', [self::shot($a), self::shot($b)], $progress);
        [$ra, $rb] = [ComplexResponse::fromTransfer($set->transfers[0]), ComplexResponse::fromTransfer($set->transfers[1])];
        $hint = ($set->transfers[0]->delay ?? $set->transfers[0]->aligned) - ($set->transfers[1]->delay ?? $set->transfers[1]->aligned);
        $solution = Align::solve($ra, $rb, $hint);
        $shift = (int) round($solution['delay']);

        $state = $this->state();
        $after = [];
        $delays = [];
        foreach ($b as $ch) {
            $delays[$ch] = (int) $state['outputs'][$ch - 8]['delay'] + $shift;
        }
        $lowest = min($delays);
        foreach ($a as $ch) {
            if ($lowest < 0) {
                $after['outputs.'.($ch - 8).'.delay'] = (int) $state['outputs'][$ch - 8]['delay'] - $lowest;
            }
        }
        foreach ($b as $ch) {
            $after['outputs.'.($ch - 8).'.delay'] = $delays[$ch] - min(0, $lowest);
            if ($solution['invert']) {
                $after['outputs.'.($ch - 8).'.phase'] = !$state['outputs'][$ch - 8]['phase'];
            }
        }
        foreach ($after as $path => $value) {
            if (\is_int($value) && $value > self::MAX_DELAY) {
                throw new \RuntimeException(\sprintf('The proposal needs %s = %d samples, above the longest delay of %d. Check the measurement.', $path, $value, self::MAX_DELAY));
            }
        }
        $moved = $solution['invert'] ? $rb->delayed($shift)->inverted() : $rb->delayed($shift);
        $proposal = [
            'groups' => [$groupA, $groupB],
            'delay' => round($solution['delay'], 2),
            'invert' => $solution['invert'],
            'fx' => round($solution['fx'], 1),
            'from' => round($solution['from'], 1),
            'to' => round($solution['to'], 1),
            'loss_before' => round($solution['lossBefore'], 2),
            'loss_after' => round($solution['lossAfter'], 2),
            'changes' => HistoryPatch::changes($state, $after),
            'curves' => [
                'a' => self::curve($ra),
                'b' => self::curve($rb),
                'before' => self::curve($ra->plus($rb)),
                'predicted' => self::curve($ra->plus($moved)),
            ],
        ];
        $session->steps['align'] = ['proposal' => $proposal, 'applied' => null, 'verify' => null] + $session->step('align');
        $this->save($session);

        return $proposal;
    }

    /**
     * Writes the proposal of $step, reads the device back and returns the values now at the changed paths.
     *
     * @return array<string, mixed>
     */
    public function apply(string $step): array
    {
        $session = $this->require();
        $proposal = $session->step($step)['proposal'] ?? throw new \RuntimeException(\sprintf('Step %s has no proposal.', $step));
        $changes = (array) ($proposal['changes'] ?? []);
        if ([] === $changes) {
            throw new \RuntimeException('The proposal changes nothing.');
        }
        Settle::wait($this->bridge);
        try {
            $this->bridge->request('history', ['changes' => $changes]);
        } catch (BridgeException $e) {
            if (409 === $e->getCode()) {
                throw new BridgeException(\sprintf('The settings changed since the proposal, run %s again. (%s)', $step, $e->getMessage()), 409, $e);
            }
            throw $e;
        }
        $paths = array_values(array_map(static fn (array $change): string => (string) $change['path'], array_filter($changes, 'is_array')));
        $session->touched = array_values(array_unique([...$session->touched, ...$paths]));
        $this->save($session);
        Settle::wait($this->bridge);
        $this->bridge->request('refresh');
        Settle::wait($this->bridge, 60.0);
        $state = $this->state();
        $applied = [];
        foreach ($paths as $path) {
            $applied[$path] = HistoryPatch::get($state, $path);
        }
        $session->steps[$step] = ['applied' => $applied] + $session->step($step);
        $this->save($session);

        return $applied;
    }

    /**
     * Measures A, B and A+B after apply and compares A+B with the predicted sum inside the region.
     *
     * @return array<string, mixed>
     */
    public function verify(string $step, ?\Closure $progress = null): array
    {
        $session = $this->require();
        $proposal = $session->step($step)['proposal'] ?? throw new \RuntimeException(\sprintf('Step %s has no proposal.', $step));
        [$groupA, $groupB] = array_map('strval', (array) $proposal['groups']);
        [$a, $b] = [$session->group($groupA), $session->group($groupB)];
        $set = $this->take($session, $step.'-verify', [self::shot($a), self::shot($b), self::shot([...$a, ...$b])], $progress);
        $measured = self::curve(ComplexResponse::fromTransfer($set->transfers[2]));
        $predicted = $proposal['curves']['predicted'];
        $deviations = [];
        foreach ($predicted['freqs'] as $i => $hz) {
            $k = array_search($hz, $measured['freqs'], true);
            if ($hz >= $proposal['from'] && $hz <= $proposal['to'] && false !== $k) {
                $deviations[] = $measured['db'][$k] - $predicted['db'][$i];
            }
        }
        if ([] === $deviations) {
            throw new \RuntimeException('The verification has no point inside the region.');
        }
        $verify = [
            'max' => round(max(array_map(abs(...), $deviations)), 2),
            'rms' => round(sqrt(array_sum(array_map(static fn (float $d): float => $d * $d, $deviations)) / \count($deviations)), 2),
            'measured' => $measured,
        ];
        $session->steps[$step] = ['verify' => $verify] + $session->step($step);
        $this->save($session);

        return $verify;
    }

    /**
     * Puts every touched path back to its backup value. Returns the changes written, none when nothing was touched.
     *
     * @return list<array{path: string, before: mixed, after: mixed}>
     */
    public function revert(): array
    {
        $session = $this->require();
        if ([] === $session->touched) {
            return [];
        }
        $backup = json_decode((string) @file_get_contents($session->backup), true);
        if (!\is_array($backup) || !\is_array($backup['device'] ?? null)) {
            throw new \RuntimeException(\sprintf('Cannot read the backup %s. Upload it in the editor to restore by hand.', $session->backup));
        }
        $after = [];
        foreach ($session->touched as $path) {
            $after[$path] = HistoryPatch::get($backup['device'], $path);
        }
        Settle::wait($this->bridge);
        $changes = HistoryPatch::changes($this->state(), $after);
        if ([] !== $changes) {
            $this->bridge->request('history', ['changes' => $changes]);
            Settle::wait($this->bridge);
        }
        $session->touched = [];
        foreach (array_keys($session->steps) as $name) {
            $session->steps[$name]['applied'] = null;
        }
        $this->save($session);

        return $changes;
    }

    /**
     * @param non-empty-list<Shot> $shots
     */
    private function take(Session $session, string $step, array $shots, ?\Closure $progress): TakeSet
    {
        $rig = $this->rigs->create($session->rig, $this->bridge, $this->directory);
        $name = \sprintf('%s-%s-%d', $session->id, $step, \count($session->step($step)['takes']) + 1);
        $set = $rig->take($shots, $name, $progress);
        $session->steps[$step] = ['takes' => [...$session->step($step)['takes'], $set->files['json'] ?? $name]] + $session->step($step);
        $this->save($session);

        return $set;
    }

    /**
     * @param non-empty-list<int> $outputs
     */
    private static function shot(array $outputs): Shot
    {
        return new Shot(implode('+', array_map(Channel::label(...), $outputs)), $outputs);
    }

    /**
     * @return array{freqs: list<float>, db: list<float>}
     */
    private static function curve(ComplexResponse $response): array
    {
        $smoothed = $response->smoothed(1 / 6);

        return ['freqs' => array_map(static fn (float $f): float => round($f, 2), $smoothed->freqs), 'db' => array_map(static fn (float $v): float => round($v, 2), $smoothed->db)];
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $state = $this->bridge->request('state');
        if (!\is_array($state) || !\is_array($state['outputs'] ?? null)) {
            throw new BridgeException('The bridge sent no device state.', 409);
        }

        return $state;
    }

    private function require(): Session
    {
        return $this->session() ?? throw new \RuntimeException('No tuning session. Start one with sdwa5-dsp:tune start.');
    }

    private function save(Session $session): void
    {
        self::write($this->path(self::SESSION), $session->toArray());
    }

    private function path(string $name): string
    {
        return $this->directory.'/'.$name;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function write(string $path, array $data): void
    {
        $directory = \dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $directory));
        }
        $temporary = $path.'.tmp';
        if (false === @file_put_contents($temporary, json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)) || !@rename($temporary, $path)) {
            @unlink($temporary);

            throw new \RuntimeException(\sprintf('Cannot write %s.', $path));
        }
    }
}
