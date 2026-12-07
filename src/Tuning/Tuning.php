<?php

namespace App\Tuning;

use App\AutoEq\TargetCurve;
use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Bridge\HistoryPatch;
use App\Measurement\Response;
use App\Model\Device;
use App\Protocol\Channel;
use App\Protocol\Labels;
use App\Protocol\Scale;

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
     * @param array{int, int, int}               $bands  PEQ bands for the group EQ, the allpass and the system EQ
     */
    public function start(array $rig, array $groups, array $bands = [3, 2, 2], string $target = 'flat'): Session
    {
        $old = $this->session();
        if (null !== $old && [] !== $old->touched) {
            throw new BridgeException('The running session changed settings. Revert or discard it first.', 409);
        }
        $this->rigs->create($rig, $this->bridge, $this->directory);
        TargetCurve::parse($target);
        $state = $this->bridge->request('state');
        $status = $this->bridge->request('status');
        if (!\is_array($state)) {
            throw new BridgeException('The bridge sent no device state.', 409);
        }
        $id = date('Ymd-His');
        $backup = $this->path('backup-'.$id.'.json');
        $preset = ['format' => Device::FILE_FORMAT, 'version' => Device::FILE_VERSION, 'device' => $state, 'riders' => \is_array($status) && \is_array($status['riders'] ?? null) ? $status['riders'] : []];
        self::write($backup, $preset);
        $session = new Session($id, $rig, $groups, $backup, bands: $bands, target: $target);
        $this->save($session);

        return $session;
    }

    /**
     * Drops the session file. Refused while an applied proposal is not reverted.
     */
    public function discard(): void
    {
        $session = $this->session();
        if (null !== $session && [] !== $session->touched) {
            throw new BridgeException('The session changed settings. Revert it first.', 409);
        }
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

        return $this->store($session, 'align', $state, $after, [$a, $b, [...$a, ...$b]], [
            'summary' => \sprintf(
                'Crossing at %.0f Hz, region %.0f to %.0f Hz. Shift %s by %+.2f samples (%+.3f ms)%s. Sum loss %.2f dB before, %.2f dB predicted.',
                $solution['fx'], $solution['from'], $solution['to'], $groupB, $solution['delay'], $solution['delay'] / 48, $solution['invert'] ? ' and invert it' : '', $solution['lossBefore'], $solution['lossAfter'],
            ),
            'delay' => round($solution['delay'], 2),
            'invert' => $solution['invert'],
            'fx' => round($solution['fx'], 1),
            'from' => round($solution['from'], 1),
            'to' => round($solution['to'], 1),
            'loss_before' => round($solution['lossBefore'], 2),
            'loss_after' => round($solution['lossAfter'], 2),
            'curves' => [
                'a' => self::curve($ra),
                'b' => self::curve($rb),
                'before' => self::curve($ra->plus($rb)),
                'predicted' => self::curve($ra->plus($moved)),
            ],
        ]);
    }

    /**
     * Step 2: the output gains the tuning starts from. Nothing is written.
     *
     * @return array<string, array<string, float>> group => output label => dB
     */
    public function gains(): array
    {
        $session = $this->require();
        $state = $this->state();
        $gains = [];
        foreach ($session->groups as $name => $outputs) {
            foreach ($outputs as $ch) {
                $gains[$name][Channel::label($ch)] = Scale::gainToDb((int) $state['outputs'][$ch - 8]['gain']);
            }
        }

        return $gains;
    }

    /**
     * Step 3: the group EQ of one group within its coherent range, on the group bands of the split.
     *
     * @return array<string, mixed> the proposal
     */
    public function equalise(string $group, ?\Closure $progress = null): array
    {
        $session = $this->require();
        $outputs = $session->group($group);
        $set = $this->take($session, 'eq', [self::shot($outputs)], $progress);
        [$low, $high] = Equalise::range($set->transfers[0]);
        $state = $this->state();
        $measured = ComplexResponse::fromTransfer($set->transfers[0])->smoothed(1 / 12);
        $eq = Equalise::propose($measured, $state, $outputs, $session->bandIndices('group'), TargetCurve::parse($session->target), $low, $high);

        return $this->store($session, 'eq', $state, $eq['after'], [$outputs], [
            'summary' => \sprintf('%d band%s on %s from %.0f to %.0f Hz.', \count($eq['bands']), 1 === \count($eq['bands']) ? '' : 's', $group, $low, $high),
            'from' => round($low, 1),
            'to' => round($high, 1),
            'warnings' => $eq['warnings'],
            'curves' => ['before' => self::rounded($measured), 'base' => self::rounded($eq['base']), 'predicted' => self::rounded($eq['predicted'])],
        ]);
    }

    /**
     * Step 4: the gain of group B so that its passband meets group A's plus $offsetDb.
     *
     * @return array<string, mixed> the proposal
     */
    public function level(string $groupA, string $groupB, float $offsetDb = 0.0, ?\Closure $progress = null): array
    {
        $session = $this->require();
        [$a, $b] = [$session->group($groupA), $session->group($groupB)];
        $set = $this->take($session, 'level', [self::shot($a), self::shot($b)], $progress);
        [$ra, $rb] = [ComplexResponse::fromTransfer($set->transfers[0]), ComplexResponse::fromTransfer($set->transfers[1])];
        [$rangeA, $rangeB] = [Equalise::range($set->transfers[0]), Equalise::range($set->transfers[1])];
        $state = $this->state();
        $level = Level::propose($ra->smoothed(1 / 6), $rb->smoothed(1 / 6), $rangeA, $rangeB, $offsetDb, $state, $b);
        // With a trim, Solo measures at 1:1.1 and every gain is exact
        if ('device' === ($session->rig['rig'] ?? null) && 0.0 === (float) ($session->rig['trim'] ?? -20.0)) {
            $level['warnings'] = [...$level['warnings'], ...Level::exaggerated($state, [...$a, ...$b])];
        }

        return $this->store($session, 'level', $state, $level['after'], [$b], [
            'summary' => \sprintf('Change the gain of %s by %+.1f dB, so that its passband sits %+.1f dB against %s.', $groupB, $level['change'], $offsetDb, $groupA),
            'change' => round($level['change'], 2),
            'from' => round($rangeB[0], 1),
            'to' => round($rangeB[1], 1),
            'warnings' => $level['warnings'],
            'curves' => ['a' => self::curve($ra), 'before' => self::curve($rb), 'predicted' => self::curve($rb->scaled($level['change']))],
        ]);
    }

    /**
     * Step 6: an allpass on one group for the phase across the crossover region of A and B.
     *
     * @return array<string, mixed> the proposal
     */
    public function phase(string $groupA, string $groupB, ?\Closure $progress = null): array
    {
        $session = $this->require();
        [$a, $b] = [$session->group($groupA), $session->group($groupB)];
        $bands = $session->bandIndices('allpass');
        if ([] === $bands) {
            throw new \RuntimeException('The band split leaves no band for an allpass.');
        }
        $set = $this->take($session, 'phase', [self::shot($a), self::shot($b)], $progress);
        [$ra, $rb] = [ComplexResponse::fromTransfer($set->transfers[0]), ComplexResponse::fromTransfer($set->transfers[1])];
        $state = $this->state();
        $match = PhaseMatch::propose($ra, $rb, $state, $a, $b, $bands[0]);

        return $this->store($session, 'phase', $state, $match['after'], [$a, $b, [...$a, ...$b]], [
            'summary' => null === $match['side']
                ? \sprintf('No allpass improves the sum around %.0f Hz by %.1f dB or more. Sum loss %.2f dB.', $match['fx'], 0.1, $match['lossBefore'])
                : \sprintf(
                    '%s at %s%s on %s, band %d. Sum loss %.2f dB before, %.2f dB predicted.',
                    Labels::PEQ_TYPES[$match['type']], Scale::formatHz(Scale::indexToHz($match['freq'])), PhaseMatch::ALLPASS2 === $match['type'] ? \sprintf(' Q %.2f', Scale::indexToQ($match['q'])) : '',
                    'a' === $match['side'] ? $groupA : $groupB, $bands[0] + 1, $match['lossBefore'], $match['lossAfter'],
                ),
            'fx' => round($match['fx'], 1),
            'from' => round($match['from'], 1),
            'to' => round($match['to'], 1),
            'loss_before' => round($match['lossBefore'], 2),
            'loss_after' => round($match['lossAfter'], 2),
            'warnings' => $match['warnings'],
            'curves' => ['before' => self::curve($ra->plus($rb)), 'predicted' => self::curve($match['predicted'])],
        ]);
    }

    /**
     * Step 7: one more mic position with every group playing, and the system EQ fitted to the average of the
     * positions since the last apply or revert, on the system bands of every output.
     *
     * @return array<string, mixed> the proposal
     */
    public function system(?\Closure $progress = null): array
    {
        $session = $this->require();
        $outputs = array_values(array_unique(array_merge(...array_values($session->groups))));
        if ([] === $outputs) {
            throw new \RuntimeException('The session has no outputs.');
        }
        $this->take($session, 'system', [self::shot($outputs)], $progress);
        $session = $this->require();
        $responses = [];
        foreach ($session->step('system')['takes'] as $file) {
            $responses[] = ComplexResponse::fromTransfer(TakeSet::read($file)->transfers[0])->smoothed(1 / 12);
        }
        \assert([] !== $responses);
        $average = Response::average($responses);
        $state = $this->state();
        $eq = Equalise::propose($average, $state, $outputs, $session->bandIndices('system'), TargetCurve::parse($session->target), 40.0, 16000.0);

        return $this->store($session, 'system', $state, $eq['after'], [$outputs], [
            'summary' => \sprintf('%d system band%s on every output, from the average of %d position%s.', \count($eq['bands']), 1 === \count($eq['bands']) ? '' : 's', \count($responses), 1 === \count($responses) ? '' : 's'),
            'from' => 40.0,
            'to' => 16000.0,
            'warnings' => $eq['warnings'],
            'curves' => ['before' => self::rounded($average), 'predicted' => self::rounded($eq['predicted'])],
        ]);
    }

    /**
     * Saves a proposal: the changes from the state to $after, the shots verify measures (the last one against
     * curves.predicted) and what the step reports.
     *
     * @param array<string, mixed>      $state
     * @param array<string, mixed>      $after
     * @param list<non-empty-list<int>> $verify
     * @param array<string, mixed>      $proposal
     *
     * @return array<string, mixed>
     */
    private function store(Session $session, string $step, array $state, array $after, array $verify, array $proposal): array
    {
        $proposal = ['changes' => HistoryPatch::changes($state, $after), 'verify' => $verify] + $proposal + ['warnings' => []];
        $session->steps[$step] = ['proposal' => $proposal, 'applied' => null, 'verify' => null] + $session->step($step);
        $this->save($session);

        return $proposal;
    }

    /**
     * Writes the proposal of $step, reads the device back and returns the values now at the changed paths. A step
     * that is applied is refused until it is proposed again or reverted. A write starts the positions of step 7
     * anew, see restartPositions().
     *
     * @return array<string, mixed>
     */
    public function apply(string $step): array
    {
        $session = $this->require();
        $proposal = $session->step($step)['proposal'] ?? throw new \RuntimeException(\sprintf('Step %s has no proposal.', $step));
        if (null !== $session->step($step)['applied']) {
            throw new BridgeException(\sprintf('Step %s is applied already. Propose it again, or revert.', $step), 409);
        }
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
        self::restartPositions($session);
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
     * Measures the shots the proposal names after apply and compares the last one with the prediction inside the
     * proposal's range.
     *
     * @return array<string, mixed>
     */
    public function verify(string $step, ?\Closure $progress = null): array
    {
        $session = $this->require();
        $proposal = $session->step($step)['proposal'] ?? throw new \RuntimeException(\sprintf('Step %s has no proposal.', $step));
        $shots = [];
        foreach ((array) ($proposal['verify'] ?? []) as $outputs) {
            $outputs = array_values(array_filter((array) $outputs, 'is_int'));
            if ([] !== $outputs) {
                $shots[] = self::shot($outputs);
            }
        }
        if ([] === $shots) {
            throw new \RuntimeException(\sprintf('The proposal of step %s names nothing to verify.', $step));
        }
        $set = $this->take($session, $step.'-verify', $shots, $progress);
        $measured = self::curve(ComplexResponse::fromTransfer($set->transfers[\count($shots) - 1]));
        $predicted = new Response(array_values(array_map(floatval(...), (array) $proposal['curves']['predicted']['freqs'])), array_values(array_map(floatval(...), (array) $proposal['curves']['predicted']['db'])));
        $deviations = [];
        foreach ($measured['freqs'] as $i => $hz) {
            if ($hz >= (float) $proposal['from'] && $hz <= (float) $proposal['to']) {
                $deviations[] = $measured['db'][$i] - $predicted->at($hz);
            }
        }
        if ([] === $deviations) {
            throw new \RuntimeException('The verification has no point inside the range.');
        }
        // A take on another day or at another volume shifts the whole curve, so only the shape counts
        $mean = array_sum($deviations) / \count($deviations);
        $verify = [
            'max' => round(max(array_map(static fn (float $d): float => abs($d - $mean), $deviations)), 2),
            'rms' => round(sqrt(array_sum(array_map(static fn (float $d): float => ($d - $mean) ** 2, $deviations)) / \count($deviations)), 2),
            'offset' => round($mean, 2),
            'measured' => $measured,
        ];
        $session = $this->require();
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
            self::restartPositions($session);
        }
        $session->touched = [];
        foreach (array_keys($session->steps) as $name) {
            $session->steps[$name]['applied'] = null;
        }
        $this->save($session);

        return $changes;
    }

    /**
     * Forgets the positions of step 7, which were measured with the settings before a write. Their files stay,
     * and take() numbers the next takes past them.
     */
    private static function restartPositions(Session $session): void
    {
        if (isset($session->steps['system'])) {
            $session->steps['system']['takes'] = [];
        }
    }

    /**
     * @param non-empty-list<Shot> $shots
     */
    private function take(Session $session, string $step, array $shots, ?\Closure $progress): TakeSet
    {
        $rig = $this->rigs->create($session->rig, $this->bridge, $this->directory);
        // A failed take leaves no JSON, so its retry gets the same name; takes dropped by restartPositions() keep theirs
        $number = \count($session->step($step)['takes']) + 1;
        while (is_file($this->path(\sprintf('%s-%s-%d.json', $session->id, $step, $number)))) {
            ++$number;
        }
        $name = \sprintf('%s-%s-%d', $session->id, $step, $number);
        $live = new Live(self::livePath($this->directory));
        $live->begin($step, \count($shots));
        try {
            $set = $rig->take($shots, $name, $progress, $live);
        } catch (\Throwable $e) {
            $live->end($e->getMessage());

            throw $e;
        }
        $live->end();
        $session->steps[$step] = ['takes' => [...$session->step($step)['takes'], $set->files['json'] ?? $name]] + $session->step($step);
        $this->save($session);

        return $set;
    }

    /**
     * The live events of the takes of the sessions in $directory, see Live.
     */
    public static function livePath(string $directory): string
    {
        return $directory.'/live.ndjson';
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
     * @return array{freqs: list<float>, db: list<float>}
     */
    private static function rounded(Response $response): array
    {
        return ['freqs' => array_map(static fn (float $f): float => round($f, 2), $response->freqs), 'db' => array_map(static fn (float $v): float => round($v, 2), $response->db)];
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
        return $this->session() ?? throw new \InvalidArgumentException('No tuning session. Start one first.');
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
