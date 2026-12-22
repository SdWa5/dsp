<?php

namespace App\Tuning;

use App\AutoEq\TargetCurve;
use App\Bridge\BridgeApi;
use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Bridge\HistoryPatch;
use App\Dcx\DcxFile;
use App\Dcx\DcxState;
use App\Measurement\FileLock;
use App\Measurement\Levels;
use App\Measurement\Playback;
use App\Measurement\Polarity;
use App\Measurement\Response;
use App\Measurement\TransferFunction;
use App\Model\Device;
use App\Protocol\Labels;
use App\Protocol\Scale;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The tuning steps on a session: take, propose, apply, verify, revert.
 *
 * start() saves the whole state as a preset file (the format of /api/download), so the editor can restore it by
 * hand. Every step that changes the session holds its lock, since a take writes back the session it read at its
 * start and would lose what the console or another browser applied meanwhile. Every write goes through the
 * bridge's guarded history op: apply sends the changes of the proposal with the values they were proposed against,
 * so a setting changed since then is refused with a 409 instead of being overwritten. revert() puts every touched
 * path back to its backup value. $beforeTake runs once, before the first take of this object, with the take's name
 * and its length in seconds when the rig knows it, so a measuring step counts down once however many takes it records
 * (the countdown, see CountdownPlayer).
 */
final class Tuning
{
    public const SESSION = 'session.json';
    /** The longest delay of an output, 680 ms */
    public const MAX_DELAY = Scale::DELAY_MAX;
    /** A verified third-octave band may lie this far from the prediction, the acceptance band of home session A3 */
    public const ACCEPT_DB = 1.0;

    /** Largest 95 % prediction half width of repeated align delays, in samples, that still counts as repeatable */
    public const ALIGN_GATE_SAMPLES = 3.0;
    /** Most align runs in one proposal; the t table of Statistics::predictionHalfWidth() ends at 10 values */
    public const ALIGN_MAX_RUNS = 10;

    /**
     * @param (\Closure(string, float|null): void)|null $beforeTake
     */
    public function __construct(
        private readonly BridgeClient $primary,
        private readonly string $directory,
        private readonly RigFactory $rigs,
        private ?\Closure $beforeTake = null,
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
        $lock = $this->lock();
        $old = $this->session();
        if (null !== $old && [] !== $old->touched) {
            throw new BridgeException('The running session changed settings. Revert or discard it first.', 409);
        }
        $bridge = DspSet::fromRig($this->primary, $rig);
        $count = $bridge instanceof DspSet ? $bridge->count() : 1;
        foreach ($groups as $name => $outputs) {
            foreach ($outputs as $ch) {
                if (Dsp::dsp($ch) > $count) {
                    throw new \InvalidArgumentException(\sprintf('Group %s names %s, but the session has %d DSP%s.', $name, Dsp::label($ch), $count, 1 === $count ? '' : 's'));
                }
            }
        }
        $this->rigs->create($rig, $bridge, $this->directory);
        TargetCurve::parse($target);
        $state = $bridge->request('state');
        $status = $bridge->request('status');
        if (!\is_array($state)) {
            throw new BridgeException('The bridge sent no device state.', 409);
        }
        $id = date('Ymd-His');
        $backup = $this->path('backup-'.$id.'.json');
        $preset = ['format' => Device::FILE_FORMAT, 'version' => Device::FILE_VERSION, 'device' => $state, 'riders' => \is_array($status) && \is_array($status['riders'] ?? null) ? $status['riders'] : []];
        self::write($backup, $preset);
        if ($bridge instanceof DspSet) {
            // The merged backup serves revert; each DSP also gets a preset of its own that the editor restores by hand
            for ($n = 1; $n <= $bridge->count(); ++$n) {
                $own = $bridge->device($n)->request('state');
                $ownStatus = $bridge->device($n)->request('status');
                $riders = \is_array($ownStatus) && \is_array($ownStatus['riders'] ?? null) ? $ownStatus['riders'] : [];
                self::write($this->path(\sprintf('backup-%s-dsp%d.json', $id, $n)), ['device' => $own, 'riders' => $riders] + $preset);
            }
        }
        $session = new Session($id, $rig, $groups, $backup, bands: $bands, target: $target);
        $this->save($session);

        return $session;
    }

    /**
     * Drops the session file. Refused while an applied proposal is not reverted.
     */
    public function discard(): void
    {
        $lock = $this->lock();
        $session = $this->session();
        if (null !== $session && [] !== $session->touched) {
            throw new BridgeException('The session changed settings. Revert it first.', 409);
        }
        @unlink($this->path(self::SESSION));
    }

    /**
     * Ends the session with its changes: the device stays as it is, the backup stays, and the session file is kept
     * under the name returned. revert() is not possible afterwards.
     */
    public function keep(): string
    {
        $lock = $this->lock();
        $name = \sprintf('session-%s.json', $this->require()->id);
        if (file_exists($this->path($name)) || !@rename($this->path(self::SESSION), $this->path($name))) {
            throw new \RuntimeException(\sprintf('Cannot keep the session as %s.', $name));
        }

        return $name;
    }

    /**
     * Step 1: every output of every group alone. With several mics the rows are the first mic's, 'mics' holds the
     * rows of every further mic and 'spread' the arrival spread of every output over the mics in ms (null without two
     * clear arrivals); mics that hear an output with opposite polarities refuse the step (see Mics). 'warnings' holds
     * the take's warnings, such as the one mic per shot of a --mic-map take, when it has any.
     *
     * @param array<string, 'low'|'high'> $expect
     *
     * @return array{set: TakeSet, rows: list<array<string, mixed>>, mics?: list<array{mic: string, rows: list<array<string, mixed>>}>, spread?: array<string, float|null>, warnings?: list<string>}
     */
    public function check(array $expect = [], ?\Closure $progress = null): array
    {
        $lock = $this->lock();
        $session = $this->require();
        $shots = [];
        foreach (array_unique(array_merge(...array_values($session->groups))) as $ch) {
            $shots[] = new Shot(Dsp::label($ch), [$ch]);
        }
        if ([] === $shots) {
            throw new \RuntimeException('The session has no outputs.');
        }
        $set = $this->take($session, 'check', $shots, $progress);
        $rows = Check::report($set, $expect);
        $warnings = [] === $set->warnings ? [] : ['warnings' => $set->warnings];
        if ([] === $set->mics) {
            return ['set' => $set, 'rows' => $rows] + $warnings;
        }
        $mics = [];
        for ($m = 1; $m < $set->micCount(); ++$m) {
            $mics[] = ['mic' => $set->micLabel($m), 'rows' => Check::report($set->forMic($m), $expect)];
        }
        $spread = [];
        foreach ($rows as $i => $row) {
            $polarities = [$set->micLabel(0) => Polarity::from($row['polarity'])];
            $arrivals = [Check::arrivalMs($set->transfers[$i])];
            foreach ($mics as $m => $mic) {
                $polarities[$mic['mic']] = Polarity::from($mic['rows'][$i]['polarity']);
                $arrivals[] = Check::arrivalMs($set->mics[$m]['transfers'][$i]);
            }
            Mics::agree($row['output'], $polarities);
            $spread[$row['output']] = null === ($ms = Mics::spread($arrivals)) ? null : round($ms, 3);
        }

        return ['set' => $set, 'rows' => $rows, 'mics' => $mics, 'spread' => $spread] + $warnings;
    }

    /**
     * Step 5: group B's delay and polarity against group A, as a proposal. Refuses, and stores nothing, when
     * either group has no clear arrival (no onset), because the search then has no reliable hint.
     *
     * With $runs from 2 to ALIGN_MAX_RUNS it takes and solves that many times and proposes the majority invert (no
     * invert on an even split) with the mean delay of the runs that share it; the curves and losses come from the
     * last of those runs. The proposal then also holds 'runs' (delay and invert of each), 'half_width' (95 %
     * prediction half width of all run delays in samples, see Statistics::predictionHalfWidth()) and 'gate': every
     * run the same invert and half_width ≤ ALIGN_GATE_SAMPLES. A failed gate adds a warning; apply stays possible.
     * A run without a clear arrival refuses the whole align and names the run.
     *
     * With several mics every run solves per mic and proposes from the first mic; the proposal adds 'mics' (delay and
     * invert of every mic in the proposed run) and 'mic_spread' (largest minus smallest delay in samples), and mics
     * that disagree on the invert refuse the step and drop its earlier proposal (see Mics). A further mic without a
     * clear arrival only warns.
     *
     * $from and $to in Hz replace the automatic region around the loudest crossing (see Align::region()), for groups
     * that share a band; a bad pair is refused before any sound. The proposal records them with 'region' "manual",
     * otherwise the automatic region with "auto".
     *
     * @return array<string, mixed> the proposal
     */
    public function align(string $groupA, string $groupB, ?\Closure $progress = null, int $runs = 1, ?float $from = null, ?float $to = null): array
    {
        $lock = $this->lock();
        if ($runs < 1 || $runs > self::ALIGN_MAX_RUNS) {
            throw new \InvalidArgumentException(\sprintf('Runs must be 1 to %d, got %d.', self::ALIGN_MAX_RUNS, $runs));
        }
        Align::check($from, $to);
        $session = $this->require();
        [$a, $b] = [$session->group($groupA), $session->group($groupB)];
        $results = [];
        for ($i = 0; $i < $runs; ++$i) {
            $results[] = $this->alignRun($session, $a, $b, $groupA, $groupB, $progress, 1 === $runs ? '' : \sprintf('Run %d of %d: ', $i + 1, $runs), $from, $to);
        }
        $invert = 2 * \count(array_filter($results, static fn (array $r): bool => $r['solution']['invert'])) > $runs;
        $majority = array_values(array_filter($results, static fn (array $r): bool => $r['solution']['invert'] === $invert));
        ['set' => $set, 'solution' => $solution] = $majority[\count($majority) - 1];
        $solution['delay'] = array_sum(array_map(static fn (array $r): float => $r['solution']['delay'], $majority)) / \count($majority);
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
        [$ra, $rb] = [ComplexResponse::fromTransfer($set->transfers[0]), ComplexResponse::fromTransfer($set->transfers[1])];
        $warnings = array_values(array_unique(array_merge(...array_map(static fn (array $r): array => $r['set']->warnings, $results))));
        [$micPart, $micText, $micWarnings] = [] === $set->mics ? [[], '', []] : Mics::alignReport($majority[\count($majority) - 1]['mics']);
        $warnings = [...$warnings, ...$micWarnings];
        $others = array_diff(array_keys($session->groups), [$groupA, $groupB]);
        if ($lowest < 0 && [] !== $others && [] !== preg_grep('/\.delay$/', $session->touched)) {
            $warnings[] = \sprintf('%1$s arrives later than %2$s, so %2$s gets %3$d samples more delay. An earlier alignment of %2$s with %4$s no longer holds after Apply. Delay that group by the same %3$d samples, or align it again.', $groupB, $groupA, -$lowest, implode(' or ', $others));
        }
        $repeat = [];
        $repeats = '';
        if ($runs > 1) {
            $delays = array_map(static fn (array $r): float => $r['solution']['delay'], $results);
            $halfWidth = (float) Statistics::predictionHalfWidth($delays);
            $gate = \count($majority) === $runs && $halfWidth <= self::ALIGN_GATE_SAMPLES;
            $repeat = [
                'runs' => array_map(static fn (array $r): array => ['delay' => round($r['solution']['delay'], 2), 'invert' => $r['solution']['invert']], $results),
                'half_width' => round($halfWidth, 2),
                'gate' => $gate,
                'warnings' => $gate ? $warnings : [...$warnings, \sprintf('align does not repeat: ± %.1f samples over %d runs (gate ± %.0f)', $halfWidth, $runs, self::ALIGN_GATE_SAMPLES)
                    .([] !== ($best = Snr::best($set->snr)) && min($best) < Snr::WARN_DB ? \sprintf(' at low SNR (best octave %+.1f dB); raise --level', min($best)) : '')],
            ];
            $repeats = \sprintf(' %d runs, a further run within ± %.1f samples (95 %% prediction, gate ± %.0f).', $runs, $halfWidth, self::ALIGN_GATE_SAMPLES);
        }

        return $this->store($session, 'align', $state, $after, [$a, $b, [...$a, ...$b]], $repeat + [
            'summary' => \sprintf(
                '%s Shift %s by %+.2f samples (%+.3f ms)%s. Sum loss %.2f dB before, %.2f dB predicted.%s',
                self::region($solution), $groupB, $solution['delay'], $solution['delay'] / 48, $solution['invert'] ? ' and invert it' : '', $solution['lossBefore'], $solution['lossAfter'], $repeats,
            ).$micText,
            'warnings' => $warnings,
            'delay' => round($solution['delay'], 2),
            'invert' => $solution['invert'],
            'fx' => round($solution['fx'], 1),
            'from' => round($solution['from'], 1),
            'to' => round($solution['to'], 1),
            'region' => $solution['region'],
            'loss_before' => round($solution['lossBefore'], 2),
            'loss_after' => round($solution['lossAfter'], 2),
            'curves' => [
                'a' => self::curve($ra),
                'b' => self::curve($rb),
                'before' => self::curve($ra->plus($rb)),
                'predicted' => self::curve(Align::predictedSum($ra, $rb, $shift, $solution['invert'])),
            ],
        ] + $micPart);
    }

    /**
     * One align take of group A and group B. Saves the full-bin solution with the take. Refuses when either
     * group has no clear arrival, with $label (such as "Run 2 of 5: ") before the message.
     *
     * @param non-empty-list<int> $a
     * @param non-empty-list<int> $b
     *
     * @return array{set: TakeSet, solution: array{delay: float, invert: bool, fx: float, from: float, to: float, region: 'auto'|'manual', lossBefore: float, lossAfter: float}, mics: array<string, array{delay: float, invert: bool, fx: float, from: float, to: float, region: 'auto'|'manual', lossBefore: float, lossAfter: float}|string>}
     */
    private function alignRun(Session $session, array $a, array $b, string $groupA, string $groupB, ?\Closure $progress, string $label, ?float $from, ?float $to): array
    {
        $set = $this->take($session, 'align', [self::shot($a), self::shot($b)], $progress);
        $solution = Align::solveTransfers($set->transfers[0], $set->transfers[1], $from, $to);
        // Without a clear arrival the hint would be the pass-1 lag, which can be far off at a low signal-to-noise ratio.
        // The refusal drops the step's earlier proposal, because this repeat no longer confirms it.
        if (null === $solution) {
            $k = null === $set->transfers[0]->onset ? 0 : 1;
            $this->refuse($session, 'align', new \RuntimeException($label.\sprintf('Group %s has no clear arrival (peak %.1f dB over the envelope median, %.0f needed), so there is nothing to align. Repeat align; if it stays, raise the level or move the mic closer.', [$groupA, $groupB][$k], $set->transfers[$k]->peakRatio, TransferFunction::PEAK_RATIO_DB)));
        }
        $mics = [];
        if ([] !== $set->mics) {
            $mics[$set->micLabel(0)] = $solution;
            foreach ($set->mics as $m => $mic) {
                try {
                    $mics[$set->micLabel($m + 1)] = Align::solveTransfers($mic['transfers'][0], $mic['transfers'][1], $from, $to) ?? 'No clear arrival of both groups.';
                } catch (\RuntimeException $e) {
                    $mics[$set->micLabel($m + 1)] = $e->getMessage();
                }
            }
        }

        self::annotate($set, ['align' => $solution] + ([] === $mics ? [] : ['align_mics' => $mics]));
        // After the save, so a refused take keeps every mic's solution
        try {
            Mics::agree($groupB.' against '.$groupA, array_map(static fn (array $s): bool => $s['invert'], array_filter($mics, 'is_array')));
        } catch (\RuntimeException $e) {
            $this->refuse($session, 'align', new \RuntimeException($label.$e->getMessage(), 0, $e));
        }

        return ['set' => $set, 'solution' => $solution, 'mics' => $mics];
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
                $gains[$name][Dsp::label($ch)] = Scale::gainToDb((int) $state['outputs'][$ch - 8]['gain']);
            }
        }

        return $gains;
    }

    /**
     * Step 3: the group EQ of one group within its coherent range clipped to the passband of its outputs' own pass
     * filters (Equalise::clip()), on the group bands of the split. With several mics it fits the power average of
     * their magnitudes, inside the first mic's coherent range.
     *
     * @return array<string, mixed> the proposal
     */
    public function equalise(string $group, ?\Closure $progress = null): array
    {
        $lock = $this->lock();
        $session = $this->require();
        $outputs = $session->group($group);
        $set = $this->take($session, 'eq', [self::shot($outputs)], $progress);
        $state = $this->state();
        [$low, $high] = Equalise::clip(Equalise::range($set->transfers[0]), Equalise::passband($state, $outputs), $group);
        $measured = Mics::magnitude($set, 0, 1 / 12);
        $eq = Equalise::propose($measured, $state, $outputs, $session->bandIndices('group'), TargetCurve::parse($session->target), $low, $high);

        return $this->store($session, 'eq', $state, $eq['after'], [$outputs], [
            'summary' => \sprintf('%d band%s on %s from %.0f to %.0f Hz.', \count($eq['bands']), 1 === \count($eq['bands']) ? '' : 's', $group, $low, $high),
            'from' => round($low, 1),
            'to' => round($high, 1),
            'warnings' => [...$set->warnings, ...$eq['warnings']],
            'curves' => ['before' => self::rounded($measured), 'base' => self::rounded($eq['base']), 'predicted' => self::rounded($eq['predicted'])],
        ]);
    }

    /**
     * Step 4: the gain of group B so that its passband meets group A's plus $offsetDb. Each group counts within its
     * coherent range clipped to its own pass filters, and both over the overlap when it spans an octave (see
     * Level::ranges()). With several mics it compares the power averages of their magnitudes, inside the first
     * mic's coherent ranges. 'from' and 'to' give the range B was measured over.
     *
     * @return array<string, mixed> the proposal
     */
    public function level(string $groupA, string $groupB, float $offsetDb = 0.0, ?\Closure $progress = null): array
    {
        $lock = $this->lock();
        $session = $this->require();
        [$a, $b] = [$session->group($groupA), $session->group($groupB)];
        $set = $this->take($session, 'level', [self::shot($a), self::shot($b)], $progress);
        [$ra, $rb] = [Mics::magnitude($set, 0, 1 / 6), Mics::magnitude($set, 1, 1 / 6)];
        $state = $this->state();
        [$rangeA, $rangeB] = Level::ranges(
            Equalise::clip(Equalise::range($set->transfers[0]), Equalise::passband($state, $a), $groupA),
            Equalise::clip(Equalise::range($set->transfers[1]), Equalise::passband($state, $b), $groupB),
        );
        $level = Level::propose($ra, $rb, $rangeA, $rangeB, $offsetDb, $state, $b);
        // With a trim, Solo measures at 1:1.1 and every gain is exact
        if ('device' === ($session->rig['rig'] ?? null) && 0.0 === (float) ($session->rig['trim'] ?? -20.0)) {
            $level['warnings'] = [...$level['warnings'], ...Level::exaggerated($state, [...$a, ...$b])];
        }

        return $this->store($session, 'level', $state, $level['after'], [$b], [
            'summary' => \sprintf('Change the gain of %s by %+.1f dB, so that its passband sits %+.1f dB against %s (%s).', $groupB, $level['change'], $offsetDb, $groupA, $rangeA === $rangeB
                ? \sprintf('both from %.0f to %.0f Hz', $rangeB[0], $rangeB[1])
                : \sprintf('%s from %.0f to %.0f Hz, %s from %.0f to %.0f Hz', $groupA, $rangeA[0], $rangeA[1], $groupB, $rangeB[0], $rangeB[1])),
            'change' => round($level['change'], 2),
            'from' => round($rangeB[0], 1),
            'to' => round($rangeB[1], 1),
            'warnings' => [...$set->warnings, ...$level['warnings']],
            'curves' => ['a' => self::rounded($ra), 'before' => self::rounded($rb), 'predicted' => [] === $set->mics && [] === $set->calibrations
                ? self::curve(ComplexResponse::fromTransfer($set->transfers[1])->scaled($level['change']))
                : self::rounded($rb->shift($level['change']))],
        ]);
    }

    /**
     * Step 6: an allpass on one group for the phase across the crossover region of A and B. With several mics every
     * mic is solved and the first mic proposes; 'mics' holds every mic's allpass and 'mic_spread' the spread of their
     * centre frequencies in Hz. Mics that disagree on whether B sums with A inverted refuse the step and drop its
     * earlier proposal (see Mics::inverts()).
     *
     * $from and $to give the region as in align(); the allpass frequency then stays inside it. The take saves the
     * first mic's match without its curve under 'phase'.
     *
     * @return array<string, mixed> the proposal
     */
    public function phase(string $groupA, string $groupB, ?\Closure $progress = null, ?float $from = null, ?float $to = null): array
    {
        $lock = $this->lock();
        Align::check($from, $to);
        $session = $this->require();
        [$a, $b] = [$session->group($groupA), $session->group($groupB)];
        $bands = $session->bandIndices('allpass');
        if ([] === $bands) {
            throw new \RuntimeException('The band split leaves no band for an allpass.');
        }
        $set = $this->take($session, 'phase', [self::shot($a), self::shot($b)], $progress);
        if ([] !== $set->mics) {
            try {
                Mics::agree($groupB.' against '.$groupA, Mics::inverts($set, $from, $to));
            } catch (\RuntimeException $e) {
                $this->refuse($session, 'phase', $e);
            }
        }
        [$ra, $rb] = [ComplexResponse::fromTransfer($set->transfers[0]), ComplexResponse::fromTransfer($set->transfers[1])];
        $state = $this->state();
        $match = PhaseMatch::propose($ra, $rb, $state, $a, $b, $bands[0], from: $from, to: $to);
        self::annotate($set, ['phase' => array_diff_key($match, ['after' => true, 'warnings' => true, 'predicted' => true])]);
        [$micPart, $micText, $micWarnings] = [] === $set->mics ? [[], '', []] : Mics::phase($set, $match, $state, $a, $b, $bands[0], $groupA, $groupB, $from, $to);
        $match['warnings'] = [...$match['warnings'], ...$micWarnings];

        return $this->store($session, 'phase', $state, $match['after'], [$a, $b, [...$a, ...$b]], [
            'summary' => self::region($match).' '.(null === $match['side']
                ? \sprintf('No allpass improves the sum by %.1f dB or more. Sum loss %.2f dB.', 0.1, $match['lossBefore'])
                : \sprintf(
                    '%s at %s%s on %s, band %d. Sum loss %.2f dB before, %.2f dB predicted.',
                    Labels::PEQ_TYPES[$match['type']], Scale::formatHz(Scale::indexToHz($match['freq'])), PhaseMatch::ALLPASS2 === $match['type'] ? \sprintf(' Q %.2f', Scale::indexToQ($match['q'])) : '',
                    'a' === $match['side'] ? $groupA : $groupB, $bands[0] + 1, $match['lossBefore'], $match['lossAfter'],
                )).$micText,
            'fx' => round($match['fx'], 1),
            'from' => round($match['from'], 1),
            'to' => round($match['to'], 1),
            'region' => $match['region'],
            'loss_before' => round($match['lossBefore'], 2),
            'loss_after' => round($match['lossAfter'], 2),
            'warnings' => [...$set->warnings, ...$match['warnings']],
            'curves' => ['before' => self::curve($ra->plus($rb)), 'predicted' => self::curve($match['predicted'])],
        ] + $micPart);
    }

    /**
     * Step 7: one more mic position with every group playing, and the system EQ fitted to the average of the
     * positions since the last apply or revert, on the system bands of every output. A position with several mics
     * counts as the power average of its mics.
     *
     * @return array<string, mixed> the proposal
     */
    public function system(?\Closure $progress = null): array
    {
        $lock = $this->lock();
        $session = $this->require();
        $outputs = array_values(array_unique(array_merge(...array_values($session->groups))));
        if ([] === $outputs) {
            throw new \RuntimeException('The session has no outputs.');
        }
        $set = $this->take($session, 'system', [self::shot($outputs)], $progress);
        $session = $this->require();
        $responses = [];
        $warnings = $set->warnings;
        foreach ($session->step('system')['takes'] as $file) {
            $position = TakeSet::read($file);
            $responses[] = Mics::magnitude($position, 0, 1 / 12);
            $warnings = [...$warnings, ...$position->warnings];
        }
        \assert([] !== $responses);
        $average = Response::average($responses);
        $state = $this->state();
        $eq = Equalise::propose($average, $state, $outputs, $session->bandIndices('system'), TargetCurve::parse($session->target), 40.0, 16000.0);

        return $this->store($session, 'system', $state, $eq['after'], [$outputs], [
            'summary' => \sprintf('%d system band%s on every output, from the average of %d position%s.', \count($eq['bands']), 1 === \count($eq['bands']) ? '' : 's', \count($responses), 1 === \count($responses) ? '' : 's'),
            'from' => 40.0,
            'to' => 16000.0,
            'warnings' => [...array_values(array_unique($warnings)), ...$eq['warnings']],
            'curves' => ['before' => self::rounded($average), 'predicted' => self::rounded($eq['predicted'])],
        ]);
    }

    /**
     * Drops the proposal of $step and throws $e: mics that disagree on a polarity contradict an earlier proposal of
     * the step, so apply must not write it.
     */
    private function refuse(Session $session, string $step, \RuntimeException $e): never
    {
        $session->steps[$step] = ['proposal' => null, 'applied' => null, 'verify' => null] + $session->step($step);
        $this->save($session);

        throw $e;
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
     * anew, see restartPositions(). Refused with a 409 while anything measures on the bridge, as is revert().
     *
     * @return array<string, mixed>
     */
    public function apply(string $step): array
    {
        $lock = $this->lock();

        return (new Playback($this->primary))->exclusive(fn (): array => $this->applyLocked($step));
    }

    /**
     * @return array<string, mixed>
     */
    private function applyLocked(string $step): array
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
        // Touched before the write: a write that lands partly, such as on a DCX2496 that fails its readback, must
        // still be reverted. revert() writes nothing for a path that holds its backup value.
        Settle::wait($this->bridge());
        $paths = array_values(array_map(static fn (array $change): string => (string) $change['path'], array_filter($changes, 'is_array')));
        $touched = $session->touched;
        $session->touched = array_values(array_unique([...$touched, ...$paths]));
        $this->save($session);
        try {
            $this->bridge()->request('history', ['changes' => $changes]);
        } catch (BridgeException $e) {
            if (409 === $e->getCode()) {
                // A conflict writes nothing
                $session->touched = $touched;
                $this->save($session);
                throw new BridgeException(\sprintf('The settings changed since the proposal, run %s again. (%s)', $step, $e->getMessage()), 409, $e);
            }
            throw $e;
        }
        self::restartPositions($session);
        $this->save($session);
        $state = Settle::reread($this->bridge());
        $applied = [];
        foreach ($paths as $path) {
            $applied[$path] = HistoryPatch::get($state, $path);
        }
        $session->steps[$step] = ['applied' => $applied] + $session->step($step);
        $this->save($session);

        return $applied;
    }

    /**
     * Sets the target values of changes of a step's proposal before apply and predicts anew with OutputChange.
     * Only the paths the proposal changes are editable, and their before values stay, so apply still refuses a
     * setting changed since the proposal. No values, or only the proposed ones, restore the proposal as it was made.
     *
     * @param array<string, mixed> $values path => raw value
     *
     * @return array<string, mixed> the proposal
     */
    public function edit(string $step, array $values): array
    {
        $lock = $this->lock();
        $session = $this->require();
        $proposal = $session->step($step)['proposal'] ?? throw new \RuntimeException(\sprintf('Step %s has no proposal.', $step));
        if (null !== $session->step($step)['applied']) {
            throw new BridgeException(\sprintf('Step %s is applied already. Revert first, then propose again.', $step), 409);
        }
        /** @var array{changes: list<array{path: string, before: mixed, after: mixed}>, curves: array<string, array{freqs: list<float>, db: list<float>}>, summary?: string, loss_after?: float|null} $proposed */
        $proposed = $proposal['proposed'] ?? array_intersect_key($proposal, array_flip(['changes', 'curves', 'summary', 'loss_after']));
        $proposedAfter = array_column($proposed['changes'], 'after', 'path');
        foreach ($values as $path => $value) {
            if (!\array_key_exists($path, $proposedAfter)) {
                throw new \InvalidArgumentException(\sprintf('%s is not part of the proposal of step %s.', $path, $step));
            }
            // The protocol carries delays up to 65535, the device holds 680 ms
            if (str_ends_with($path, '.delay') && \is_int($value) && $value > self::MAX_DELAY) {
                throw new \InvalidArgumentException(\sprintf('%s takes at most %d samples, got %d.', $path, self::MAX_DELAY, $value));
            }
            if (get_debug_type($value) !== get_debug_type($proposedAfter[$path])) {
                throw new \InvalidArgumentException(\sprintf('%s takes a %s, got %s.', $path, get_debug_type($proposedAfter[$path]), get_debug_type($value)));
            }
        }
        $edited = array_keys(array_filter($values, static fn (mixed $value, string $path): bool => $value !== $proposedAfter[$path], \ARRAY_FILTER_USE_BOTH));
        if ([] === $edited) {
            $proposal = $proposed + $proposal;
            unset($proposal['proposed'], $proposal['edited']);

            return $this->storeEdit($session, $step, $proposal);
        }

        $changes = [];
        foreach ($proposed['changes'] as $change) {
            $after = \array_key_exists($change['path'], $values) ? $values[$change['path']] : $change['after'];
            if ($after !== $change['before']) {
                $changes[] = ['path' => $change['path'], 'before' => $change['before'], 'after' => $after];
            }
        }
        // Validates only: frames() refuses an invalid value with 400 and a setting changed since the proposal with 409
        $state = $this->state();
        try {
            HistoryPatch::frames($state, $changes);
        } catch (BridgeException $e) {
            if (409 === $e->getCode()) {
                throw new BridgeException(\sprintf('The settings changed since the proposal, run %s again. (%s)', $step, $e->getMessage()), 409, $e);
            }
            throw $e;
        }

        $verify = array_map(static fn (mixed $outputs): array => array_values(array_filter((array) $outputs, 'is_int')), array_values((array) ($proposal['verify'] ?? [])));
        $predicted = match ($step) {
            'eq', 'level', 'system' => self::changed($proposed['curves']['before'], OutputChange::of($state, $verify[0], $changes)),
            'align', 'phase' => $this->sumChanged($session, $step, $state, $verify, $changes),
            default => throw new \InvalidArgumentException(\sprintf('Step %s takes no edits.', $step)),
        };
        $proposal = [
            'proposed' => $proposed,
            'changes' => $changes,
            'curves' => ['predicted' => $predicted] + $proposed['curves'],
            'edited' => $edited,
            'summary' => \sprintf('%s Edited by hand: %d setting%s; the curve shows the new prediction.', $proposed['summary'] ?? '', \count($edited), 1 === \count($edited) ? '' : 's'),
        ] + $proposal;
        if (\in_array($step, ['align', 'phase'], true)) {
            $proposal['loss_after'] = null;
        }

        return $this->storeEdit($session, $step, $proposal);
    }

    /**
     * @param array<string, mixed> $proposal
     *
     * @return array<string, mixed>
     */
    private function storeEdit(Session $session, string $step, array $proposal): array
    {
        $session->steps[$step] = ['proposal' => $proposal, 'verify' => null] + $session->step($step);
        $this->save($session);

        return $proposal;
    }

    /**
     * A stored magnitude curve with the change added.
     *
     * @param array{freqs: list<float>, db: list<float>} $curve
     *
     * @return array{freqs: list<float>, db: list<float>}
     */
    private static function changed(array $curve, OutputChange $change): array
    {
        return ['freqs' => $curve['freqs'], 'db' => array_map(
            static fn (float|int $hz, float|int $db): float => round($db + $change->db((float) $hz), 2),
            $curve['freqs'], $curve['db'],
        )];
    }

    /**
     * The sum of both groups of the step's last take, each through its change. The take JSON holds 1/48-octave
     * points, so even an unchanged sum differs slightly from the curve stored with the proposal.
     *
     * @param array<string, mixed>                                   $state
     * @param list<list<int>>                                        $verify
     * @param list<array{path: string, before: mixed, after: mixed}> $changes
     *
     * @return array{freqs: list<float>, db: list<float>}
     */
    private function sumChanged(Session $session, string $step, array $state, array $verify, array $changes): array
    {
        $takes = $session->step($step)['takes'];
        $file = end($takes);
        if (false === $file) {
            throw new \RuntimeException(\sprintf('Step %s has no take.', $step));
        }
        $set = TakeSet::read($file);
        [$ra, $rb] = [ComplexResponse::fromTransfer($set->transfers[0]), ComplexResponse::fromTransfer($set->transfers[1])];

        return self::curve($ra->times(OutputChange::of($state, $verify[0], $changes))->plus($rb->times(OutputChange::of($state, $verify[1], $changes))));
    }

    /**
     * Measures the shots the proposal names after apply and compares the last one with the prediction inside the
     * proposal's range: point numbers (max, rms, offset) and a verdict on its third-octave bands (see bandVerdict()).
     * The magnitude steps (eq, level, system) compare the power average of the mics, align and phase the first mic,
     * as their proposals predict.
     *
     * @return array<string, mixed>
     */
    public function verify(string $step, ?\Closure $progress = null): array
    {
        $lock = $this->lock();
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
        $last = \count($shots) - 1;
        $combined = \in_array($step, ['eq', 'level', 'system'], true);
        $measured = $combined ? self::rounded(Mics::magnitude($set, $last, 1 / 6)) : self::curve(ComplexResponse::fromTransfer($set->transfers[$last]));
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
            'warnings' => $set->warnings,
        ] + self::bandVerdict($combined ? Mics::bands($set, $last) : $set->transfers[$last]->bands, $predicted, (float) $proposal['from'], (float) $proposal['to']);
        $session = $this->require();
        $session->steps[$step] = ['verify' => $verify] + $session->step($step);
        $this->save($session);

        return $verify;
    }

    /**
     * Third-octave verdict of a verification: each band inside $from × 0.99 to $to × 1.01 minus the prediction at its
     * centre, less the mean of those differences (a take on another day or at another volume shifts the whole
     * curve). It passes when every band lies within ACCEPT_DB; with fewer than two bands in range, such as a narrow
     * allpass region, pass is null and the point numbers stay the only result. A band at Levels::FLOOR, which no mic
     * heard, counts as no band, so silence never passes. Bands rather than points, because a
     * headset mic with γ² ≤ 0.89 leaves too few trustworthy points (home session A3). bandOffset is the mean band
     * difference removed before judging.
     *
     * @param list<array{hz: float, label: string, db: float}> $bands
     *
     * @return array{bands: list<array{label: string, hz: float, deviation: float}>, worst: string|null, limit: float, pass: bool|null, bandOffset: float}
     */
    public static function bandVerdict(array $bands, Response $predicted, float $from, float $to): array
    {
        $inside = array_values(array_filter($bands, static fn (array $b): bool => $b['hz'] >= $from * 0.99 && $b['hz'] <= $to * 1.01 && $b['db'] > Levels::FLOOR));
        $differences = array_map(static fn (array $b): float => $b['db'] - $predicted->at($b['hz']), $inside);
        $mean = [] === $differences ? 0.0 : array_sum($differences) / \count($differences);
        $rows = [];
        $worst = null;
        foreach ($inside as $i => $band) {
            $rows[] = ['label' => $band['label'], 'hz' => $band['hz'], 'deviation' => round($differences[$i] - $mean, 2) ?: 0.0];
            if (null === $worst || abs($differences[$i] - $mean) > abs($rows[$worst]['deviation'])) {
                $worst = $i;
            }
        }
        $enough = \count($rows) >= 2;

        return [
            'bands' => $rows,
            'worst' => $enough ? $rows[(int) $worst]['label'] : null,
            'limit' => self::ACCEPT_DB,
            'pass' => $enough ? max(array_map(static fn (array $r): float => abs($r['deviation']), $rows)) <= self::ACCEPT_DB : null,
            'bandOffset' => round($mean, 2),
        ];
    }

    /**
     * Runs a write outside a step, such as that of `tune set`, under the locks of apply(). The session, if there is
     * one, records the paths first, so revert() also restores a write that failed halfway.
     *
     * @param list<string>     $paths
     * @param \Closure(): void $write
     */
    public function touch(array $paths, \Closure $write): void
    {
        $lock = $this->lock();
        (new Playback($this->primary))->exclusive(function () use ($paths, $write): void {
            $session = $this->session();
            if (null !== $session) {
                $session->touched = array_values(array_unique([...$session->touched, ...$paths]));
                $this->save($session);
            }
            $write();
        });
    }

    /**
     * Puts every touched path back to its backup value. Returns the changes written, none when nothing was touched.
     * Paths on a DCX2496 go back natively from its per-DSP backup, see DspSet::revertNative().
     *
     * @return list<array{path: string, before: mixed, after: mixed}>
     */
    public function revert(): array
    {
        $lock = $this->lock();

        return (new Playback($this->primary))->exclusive(fn (): array => $this->revertLocked());
    }

    /**
     * @return list<array{path: string, before: mixed, after: mixed}>
     */
    private function revertLocked(): array
    {
        $session = $this->require();
        if ([] === $session->touched) {
            return [];
        }
        $backup = json_decode((string) @file_get_contents($session->backup), true);
        if (!\is_array($backup) || !\is_array($backup['device'] ?? null)) {
            throw new \RuntimeException(\sprintf('Cannot read the backup %s. Upload it in the editor to restore by hand.', $session->backup));
        }
        // One bridge for all of it: a second one could not lock the serial port of a DCX2496 that the first one holds
        $bridge = $this->bridge($session);
        $paths = $session->touched;
        $native = [];
        if ($bridge instanceof DspSet) {
            ['rest' => $paths, 'native' => $native] = $bridge->revertNative($paths, fn (int $dsp): DcxState => DcxFile::load($this->path(\sprintf('backup-%s-dsp%d.json', $session->id, $dsp))));
        }
        $after = [];
        foreach ($paths as $path) {
            $after[$path] = HistoryPatch::get($backup['device'], $path);
        }
        // From the device, since the bridge's own copy also holds writes the device never took
        $changes = [] === $after ? [] : HistoryPatch::changes(Settle::reread($bridge), $after);
        if ([] !== $changes) {
            $bridge->request('history', ['changes' => $changes]);
        }
        if ([] !== $changes || [] !== $native) {
            self::restartPositions($session);
            $this->save($session);
            if ([] !== $missing = array_column(HistoryPatch::changes(Settle::reread($bridge), $after), 'path')) {
                throw new BridgeException(\sprintf('The revert did not reach the device: %s. The session still counts its settings as changed, so run revert again.', implode(', ', $missing)), 502);
            }
        }
        $session->touched = [];
        foreach (array_keys($session->steps) as $name) {
            $session->steps[$name]['applied'] = null;
        }
        $this->save($session);

        return [...$native, ...$changes];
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
        $rig = $this->rigs->create($session->rig, $this->bridge($session), $this->directory);
        // A failed take leaves no JSON, so its retry gets the same name; takes dropped by restartPositions() keep theirs
        $number = \count($session->step($step)['takes']) + 1;
        while (is_file($this->path(\sprintf('%s-%s-%d.json', $session->id, $step, $number)))) {
            ++$number;
        }
        $name = \sprintf('%s-%s-%d', $session->id, $step, $number);
        if (null !== $before = $this->beforeTake) {
            $this->beforeTake = null;
            $before($name, RigFactory::seconds($session->rig, \count($shots)));
        }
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
     * The summary sentence on the region of align or phase: the automatic one around the crossing, or the given one.
     *
     * @param array{fx: float, from: float, to: float, region: 'auto'|'manual'} $solution
     */
    private static function region(array $solution): string
    {
        return 'manual' === $solution['region']
            ? \sprintf('Given region %.0f to %.0f Hz, centre %.0f Hz.', $solution['from'], $solution['to'], $solution['fx'])
            : \sprintf('Crossing at %.0f Hz, region %.0f to %.0f Hz.', $solution['fx'], $solution['from'], $solution['to']);
    }

    /**
     * Adds keys to the JSON of a saved take; a take without a file is left as it is.
     *
     * @param array<string, mixed> $keys
     */
    private static function annotate(TakeSet $set, array $keys): void
    {
        if (!isset($set->files['json'])) {
            return;
        }
        $path = $set->files['json'];
        $take = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        (new Filesystem())->dumpFile($path, json_encode(array_replace($take, $keys), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
    }

    /**
     * @param non-empty-list<int> $outputs
     */
    private static function shot(array $outputs): Shot
    {
        return new Shot(implode('+', array_map(Dsp::label(...), $outputs)), $outputs);
    }

    /**
     * Magnitude curve smoothed at 1/6 octave, rounded for tuning proposals and reports.
     *
     * @return array{freqs: list<float>, db: list<float>}
     */
    public static function curve(ComplexResponse $response): array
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
        return self::stateOf($this->bridge());
    }

    /**
     * @return array<string, mixed>
     */
    private static function stateOf(BridgeApi $bridge): array
    {
        $state = $bridge->request('state');
        if (!\is_array($state) || !\is_array($state['outputs'] ?? null)) {
            throw new BridgeException('The bridge sent no device state.', 409);
        }

        return $state;
    }

    /**
     * The bridge of the running session's DSPs, see DspSet::fromRig().
     */
    private function bridge(?Session $session = null): BridgeApi
    {
        return DspSet::fromRig($this->primary, ($session ?? $this->require())->rig);
    }

    /**
     * The lock of the session, held until the returned handle goes out of scope at the end of the calling step. A
     * held lock throws a BridgeException with code 409.
     *
     * @return resource
     */
    private function lock()
    {
        self::directory($this->directory);

        return FileLock::acquire($this->path('session.lock'), 'Another step of this tuning session is running.');
    }

    private static function directory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $directory));
        }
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
        self::directory(\dirname($path));
        $temporary = $path.'.tmp';
        if (false === @file_put_contents($temporary, json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)) || !@rename($temporary, $path)) {
            @unlink($temporary);

            throw new \RuntimeException(\sprintf('Cannot write %s.', $path));
        }
    }
}
