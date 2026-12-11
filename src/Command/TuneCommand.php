<?php

namespace App\Command;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Bridge\HistoryPatch;
use App\Measurement\Duplex;
use App\Measurement\Interrupt;
use App\Measurement\Jit;
use App\Measurement\Levels;
use App\Measurement\RecorderFactory;
use App\Measurement\Transfer;
use App\Protocol\Channel;
use App\Tuning\DeviceRig;
use App\Tuning\Dsp;
use App\Tuning\RigFactory;
use App\Tuning\Settle;
use App\Tuning\Shot;
use App\Tuning\Snr;
use App\Tuning\TakeContext;
use App\Tuning\TakeSet;
use App\Tuning\Tuning;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * System tuning in steps, see docs/automation.md.
 *
 * "take" measures shots, each a comma list of outputs that play together, in one take set on a rig. The laptop
 * rig plays the outputs of the simulated device in software on a sound card and records one mic, so it measures
 * delays, polarity and response differences between the shots of one take. The device rig plays the DSP's test
 * tone per shot and analyses the mic against a reference loopback (see DeviceRig).
 *
 * "set" writes raw state values through the bridge's guarded history op, e.g. outputs.1.phase=true. It refuses
 * when a value changed between its read and the write.
 *
 * "start" opens a tuning session with a rig and groups of outputs and backs up the whole state. "check" runs step 1
 * on every output, "gains" shows step 2, "eq <group>" proposes step 3, "level <A> <B>" step 4, "align <A> <B>"
 * step 5, "phase <A> <B>" step 6 and "system" step 7, one mic position per call. "edit <step> <path>=<value>…"
 * changes values of a proposal before apply and predicts anew, without values it restores the proposal.
 * "apply <step>" writes the proposal after a confirmation, "verify <step>" measures the result against the
 * prediction, "revert" puts every changed setting back, "status" shows the session and "discard" drops it (see
 * Tuning).
 */
#[AsCommand('sdwa5-dsp:tune', 'System tuning: measure shots on a rig and write settings (needs a running bridge)')]
final class TuneCommand extends Command implements SignalableCommandInterface
{
    private readonly Interrupt $interrupt;

    public function __construct(
        #[Autowire('%sdwa5_dsp.bridge_socket%')]
        private readonly string $defaultSocket,
        #[Autowire('%sdwa5_dsp.tuning_dir%')]
        private readonly string $defaultDirectory,
        private readonly Duplex $duplex,
        private readonly RecorderFactory $recorders = new RecorderFactory(),
    ) {
        parent::__construct();
        $this->interrupt = new Interrupt();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, 'take, context, set, start, check, gains, eq, level, align, phase, system, edit, apply, verify, revert, status or discard')
            ->addArgument('args', InputArgument::IS_ARRAY, 'take: shots, each a comma list of outputs such as out1,out2. context: nothing, see --thermal. set: <path>=<value> pairs of raw state values such as outputs.1.phase=true; freq is a frequency index 0..300 (200 = 2 kHz), slope an index 0..20 into Labels::SLOPES (10 = LK -24), delay samples at 48 kHz; out-of-range values are refused, and revert restores them in a session. eq: a group. level, align, phase: two groups. edit: the step and <path>=<value> pairs of its proposal, none to restore it. apply, verify: the step, e.g. align')
            ->addOption('bands', null, InputOption::VALUE_REQUIRED, 'start: PEQ bands per output for the group EQ, the allpass and the system EQ', '3,2,2')
            ->addOption('target', null, InputOption::VALUE_REQUIRED, 'start: target curve, flat, tilt:<dB per octave> or file:<path>', 'flat')
            ->addOption('offset', null, InputOption::VALUE_REQUIRED, 'level: dB of the second group against the first', '0')
            ->addOption('runs', null, InputOption::VALUE_REQUIRED, 'align: takes to solve; above 1 the proposal gets a repeatability gate', '1')
            ->addOption('group', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'start: a group of outputs as <name>:<outputs>, e.g. low:out1 or high:out2,dsp2:out4 (repeatable)')
            ->addOption('expect', null, InputOption::VALUE_REQUIRED, 'check: the band each output should play, e.g. out1:low,out2:high')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'apply: write without asking')
            ->addOption('rig', null, InputOption::VALUE_REQUIRED, 'Rig: laptop (software outputs of the simulated device on a sound card) or device (the DSP with a reference loopback)', 'laptop')
            ->addOption('playback', null, InputOption::VALUE_REQUIRED, 'ALSA playback device of the laptop rig', 'default')
            ->addOption('device', 'd', InputOption::VALUE_REQUIRED, 'ALSA capture device', $this->recorders->defaultDevice())
            ->addOption('mic-channel', null, InputOption::VALUE_REQUIRED, 'Captured channel of the mic (1-based)', '1')
            ->addOption('dsp', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'start, device rig: a further DSP as <socket>,<reference input>[,<reference output>], DSP 2 first; its outputs are dsp2:out1 and so on (repeatable)')
            ->addOption('map', null, InputOption::VALUE_REQUIRED, 'Laptop rig: DSP outputs to laptop playback channels', 'out1:1,out2:2')
            ->addOption('level', null, InputOption::VALUE_REQUIRED, 'Laptop rig: excitation level in dBFS RMS', '-20')
            ->addOption('periods', null, InputOption::VALUE_REQUIRED, 'Laptop rig: analysed periods per shot', '3')
            ->addOption('seed', null, InputOption::VALUE_REQUIRED, 'Laptop rig: seed of the excitation (default: a fresh one per take)')
            ->addOption('period', null, InputOption::VALUE_REQUIRED, 'Laptop rig: period of the excitation in samples, 65536 (1.37 s), 131072 (2.73 s) for a hall or 262144 (5.46 s); it must outlast the room\'s decay', '65536')
            ->addOption('reference-output', null, InputOption::VALUE_REQUIRED, 'Device rig: output that plays into the loopback; out7 at the event, where OUT6 feeds the DCX2496', DeviceRig::REFERENCE_OUTPUT)
            ->addOption('reference-input', null, InputOption::VALUE_REQUIRED, 'Device rig: input of the interface that records the loopback', '6')
            ->addOption('trim', null, InputOption::VALUE_REQUIRED, 'Device rig: dB added to the gain of every played output except the reference', '-20')
            ->addOption('mic-map', null, InputOption::VALUE_REQUIRED, 'Device rig: inputs per output where they differ from --mic-channel, e.g. out7:5,out5:7')
            ->addOption('save', null, InputOption::VALUE_REQUIRED, 'Base name of the take files in --dir (default: take-<time>)')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Directory for takes (default: var/tuning)')
            ->addOption('amp', null, InputOption::VALUE_REQUIRED, 'take: amp settings stored in the take context, e.g. "rotel=-10dB tv=25"')
            ->addOption('position', null, InputOption::VALUE_REQUIRED, 'take: geometry key of the mic, phone and device positions, e.g. p2')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'take: free note stored in the take context, e.g. who is in the room')
            ->addOption('thermal', null, InputOption::VALUE_REQUIRED, 'context: file with `journalctl -u thermal-log -o short-iso` output, merged into the context of every take in --dir')
            ->addOption('socket', 's', InputOption::VALUE_REQUIRED, 'Bridge socket (default: $SDWA5_DSP_BRIDGE_SOCKET or var/bridge.sock)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Jit::enable();
        $io = new SymfonyStyle($input, $output);
        $bridge = new BridgeClient(self::optional($input, 'socket') ?? $this->defaultSocket);
        /** @var list<string> $args */
        $args = $input->getArgument('args');
        $tuning = new Tuning($bridge, self::optional($input, 'dir') ?? $this->defaultDirectory, new RigFactory($this->duplex, $this->interrupt, $this->recorders));
        $progress = static fn (string $line) => $io->writeln($line);
        try {
            return match ($input->getArgument('action')) {
                'take' => $this->take($bridge, $args, $input, $io),
                'context' => $this->context($input, $io),
                'set' => self::set($bridge, $tuning, $args, $io),
                'start' => self::start($tuning, $input, $io),
                'check' => self::check($tuning, $input, $io, $progress),
                'gains' => self::gains($tuning, $io),
                'eq' => self::proposal($tuning->equalise(self::group($args), $progress), 'eq', $io),
                'level' => self::proposal($tuning->level(...self::pair($args), offsetDb: self::number($input, 'offset'), progress: $progress), 'level', $io),
                'align' => self::proposal($tuning->align(...self::pair($args), progress: $progress, runs: self::whole($input, 'runs')), 'align', $io),
                'phase' => self::proposal($tuning->phase(...self::pair($args), progress: $progress), 'phase', $io),
                'system' => self::proposal($tuning->system($progress), 'system', $io),
                'edit' => self::edit($tuning, $args, $io),
                'apply' => self::apply($tuning, $args, $input, $io),
                'verify' => self::verify($tuning, $args, $io, $progress),
                'revert' => self::revert($tuning, $io),
                'status' => self::status($tuning, $io),
                'discard' => self::discard($tuning, $io),
                default => throw new \InvalidArgumentException(\sprintf('Unknown action "%s", see --help.', $input->getArgument('action'))),
            };
        } catch (BridgeException|\RuntimeException|\InvalidArgumentException|\LengthException|\JsonException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return \defined('SIGINT') ? [\SIGINT, \SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->interrupt->trigger();

        return false;
    }

    /**
     * @param list<string> $args
     */
    private function take(BridgeClient $bridge, array $args, InputInterface $input, SymfonyStyle $io): int
    {
        if ([] === $args) {
            throw new \InvalidArgumentException('Name at least one shot, e.g. out1 out2 out1,out2.');
        }
        $shots = array_map(Shot::parse(...), $args);
        $name = self::optional($input, 'save') ?? 'take-'.date('Ymd-His');
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
            throw new \InvalidArgumentException('--save takes a file name without a directory, of letters, digits, dot, dash and underscore.');
        }
        $rig = (new RigFactory($this->duplex, $this->interrupt, $this->recorders))->create(self::rig($input), $bridge, self::optional($input, 'dir') ?? $this->defaultDirectory);
        $before = TakeContext::snapshot();
        $set = $rig->take($shots, $name, static fn (string $line) => $io->writeln($line));
        self::report($set, $io);
        $io->writeln(\sprintf('Saved %s.', $set->files['json']));
        $context = TakeContext::merge($set->files['json'], [
            'before' => $before,
            'after' => TakeContext::snapshot(),
            'amp' => self::optional($input, 'amp'),
            'position' => self::optional($input, 'position'),
            'note' => self::optional($input, 'note'),
            'mixer' => TakeContext::mixer(),
        ]);
        $io->writeln(\sprintf('Saved %s; add fans with tune context --thermal.', $context));
        if (Snr::dead($set->snr)) {
            $io->error(\sprintf('No shot rises %.0f dB above the room in any octave: mic muted, wrong input or speakers off. The take is kept.', Snr::DEAD_DB));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * Merges the thermal-log samples of each take's time span into its context file.
     */
    private function context(InputInterface $input, SymfonyStyle $io): int
    {
        $file = self::optional($input, 'thermal') ?? throw new \InvalidArgumentException('context takes --thermal=<file> with `journalctl -u thermal-log -o short-iso` output.');
        $journal = is_readable($file) ? file_get_contents($file) : false;
        if (false === $journal) {
            throw new \InvalidArgumentException(\sprintf('Cannot read the thermal journal %s.', $file));
        }
        $dir = rtrim(self::optional($input, 'dir') ?? $this->defaultDirectory, '/');
        $rows = [];
        foreach (glob($dir.'/*.json') ?: [] as $path) {
            $take = json_decode((string) file_get_contents($path), true);
            if (!\is_array($take) || !isset($take['shots']) || null === ($window = TakeContext::window($take, $dir))) {
                continue;
            }
            $samples = TakeContext::thermal($journal, $window['from'], $window['to']);
            $summary = TakeContext::summary($samples);
            TakeContext::merge($path, ['span' => ['from' => date(\DATE_ATOM, $window['from']), 'to' => date(\DATE_ATOM, $window['to']), 'length' => $window['length']], 'thermal' => $samples, 'thermal_summary' => $summary]);
            $rows[] = [basename($path, '.json'), \count($samples), null === $summary['fan_rpm'] ? '-' : round($summary['fan_rpm']), $summary['pkg_c_max'] ?? '-'];
        }
        $io->table(['Take', 'Samples', 'Mean fan RPM', 'Max pkg °C'], $rows);

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $args
     */
    private static function set(BridgeClient $bridge, Tuning $tuning, array $args, SymfonyStyle $io): int
    {
        if ([] === $args) {
            throw new \InvalidArgumentException('Name at least one <path>=<value>, e.g. outputs.1.phase=true.');
        }
        $after = self::values($args);
        $state = $bridge->request('state');
        if (!\is_array($state)) {
            throw new BridgeException('The bridge sent no device state.', 409);
        }
        $changes = HistoryPatch::changes($state, $after);
        if ([] === $changes) {
            $io->writeln('Nothing to change.');

            return Command::SUCCESS;
        }
        // Builds the frames locally first, so a value out of the device range fails before any write
        HistoryPatch::frames($state, $changes);
        $bridge->request('history', ['changes' => $changes]);
        $tuning->touch(array_column($changes, 'path'));
        Settle::wait($bridge);
        $now = $bridge->request('state');
        $io->table(['Setting', 'Before', 'After'], array_map(static fn (array $change): array => [
            $change['path'],
            json_encode($change['before'], \JSON_THROW_ON_ERROR),
            json_encode(\is_array($now) ? HistoryPatch::get($now, $change['path']) : null, \JSON_THROW_ON_ERROR),
        ], $changes));

        return Command::SUCCESS;
    }

    private static function start(Tuning $tuning, InputInterface $input, SymfonyStyle $io): int
    {
        $groups = [];
        foreach ((array) $input->getOption('group') as $value) {
            if (!\is_string($value) || !preg_match('/^([a-z0-9_-]+):(.+)$/', $value, $m)) {
                throw new \InvalidArgumentException(\sprintf('--group takes <name>:<outputs>, e.g. low:out1, got "%s".', \is_string($value) ? $value : ''));
            }
            $groups[$m[1]] = Shot::parse($m[2])->outputs;
        }
        $split = array_map(trim(...), explode(',', (string) self::optional($input, 'bands')));
        if (3 !== \count($split) || [] !== array_filter($split, static fn (string $n): bool => !ctype_digit($n))) {
            throw new \InvalidArgumentException('--bands takes three counts such as 3,2,2.');
        }
        $session = $tuning->start(self::rig($input), $groups, [(int) $split[0], (int) $split[1], (int) $split[2]], (string) self::optional($input, 'target'));
        $io->success(\sprintf('Session %s with %s. Backup in %s.', $session->id, implode(', ', array_map(
            static fn (string $name, array $outputs): string => $name.' = '.implode('+', array_map(Dsp::label(...), $outputs)),
            array_keys($session->groups), $session->groups,
        )), $session->backup));

        return Command::SUCCESS;
    }

    /**
     * @param \Closure(string): void $progress
     */
    private static function check(Tuning $tuning, InputInterface $input, SymfonyStyle $io, \Closure $progress): int
    {
        $expect = [];
        if (null !== ($value = self::optional($input, 'expect'))) {
            foreach (explode(',', $value) as $pair) {
                if (!preg_match('/^\s*((?:dsp\d+:)?out[1-8]):(low|high)\s*$/i', $pair, $m)) {
                    throw new \InvalidArgumentException(\sprintf('--expect takes pairs such as out1:low, got "%s".', $pair));
                }
                $expect[Dsp::label(Dsp::parse($m[1]))] = 'low' === strtolower($m[2]) ? 'low' : 'high';
            }
        }
        $result = $tuning->check($expect, $progress);
        $io->table(['Output', 'RMS', 'Coherent', 'Polarity', 'Delay', 'SNR', 'Flags'], array_map(static fn (array $row): array => [
            $row['output'],
            \sprintf('%.1f dBFS', $row['rms']),
            $row['coherent'],
            $row['polarity'],
            null === $row['delayMs'] ? '–' : \sprintf('%.3f ms', $row['delayMs']),
            null === $row['snr'] ? '–' : \sprintf('%.1f dB', $row['snr']),
            [] === $row['flags'] ? 'ok' : implode(', ', $row['flags']),
        ], $result['rows']));

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $args
     */
    private static function group(array $args): string
    {
        if (1 !== \count($args)) {
            throw new \InvalidArgumentException('Name one group, e.g. eq low.');
        }

        return $args[0];
    }

    /**
     * @param list<string> $args
     *
     * @return array{groupA: string, groupB: string}
     */
    private static function pair(array $args): array
    {
        if (2 !== \count($args)) {
            throw new \InvalidArgumentException('Name two groups, e.g. align low high.');
        }

        return ['groupA' => $args[0], 'groupB' => $args[1]];
    }

    private static function gains(Tuning $tuning, SymfonyStyle $io): int
    {
        $rows = [];
        foreach ($tuning->gains() as $group => $outputs) {
            foreach ($outputs as $label => $db) {
                $rows[] = [$group, $label, \sprintf('%+.1f dB', $db)];
            }
        }
        $io->table(['Group', 'Output', 'Gain'], $rows);

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $proposal
     */
    private static function proposal(array $proposal, string $step, SymfonyStyle $io): int
    {
        $io->writeln((string) ($proposal['summary'] ?? ''));
        if ([] !== ($warnings = array_values(array_map(strval(...), (array) ($proposal['warnings'] ?? []))))) {
            $io->warning($warnings);
        }
        if ([] === (array) ($proposal['changes'] ?? [])) {
            $io->writeln('Nothing to change.');

            return Command::SUCCESS;
        }
        self::changes((array) $proposal['changes'], $io);
        $io->writeln(\sprintf('Apply with sdwa5-dsp:tune apply %s.', $step));

        return Command::SUCCESS;
    }

    /**
     * Raw state values of <path>=<value> arguments: true and false, integers, else the string. A repeated path keeps
     * its last value.
     *
     * @param list<string> $args
     *
     * @return array<string, bool|int|string>
     */
    private static function values(array $args): array
    {
        $values = [];
        foreach ($args as $arg) {
            if (!preg_match('/^([a-z_]+(?:\.[a-z0-9_]+)+)=(.*)$/', $arg, $m)) {
                throw new \InvalidArgumentException(\sprintf('"%s" is no <path>=<value>.', $arg));
            }
            $values[$m[1]] = match (true) {
                'true' === $m[2] => true,
                'false' === $m[2] => false,
                1 === preg_match('/^-?\d+$/', $m[2]) => (int) $m[2],
                default => $m[2],
            };
        }

        return $values;
    }

    /**
     * Sets values of a step's proposal before apply, or restores the proposal without values.
     *
     * @param list<string> $args
     */
    private static function edit(Tuning $tuning, array $args, SymfonyStyle $io): int
    {
        $step = array_shift($args) ?? throw new \InvalidArgumentException('edit takes a step and <path>=<value> pairs of its proposal, e.g. edit align outputs.1.delay=6.');

        return self::proposal($tuning->edit($step, self::values($args)), $step, $io);
    }

    /**
     * @param list<string> $args
     */
    private static function apply(Tuning $tuning, array $args, InputInterface $input, SymfonyStyle $io): int
    {
        $step = $args[0] ?? throw new \InvalidArgumentException('apply takes a step, e.g. apply align.');
        $proposal = $tuning->session()?->step($step)['proposal'] ?? throw new \RuntimeException(\sprintf('Step %s has no proposal.', $step));
        self::changes((array) ($proposal['changes'] ?? []), $io);
        if (!$input->getOption('yes') && !$io->confirm('Write these settings to the device?', false)) {
            $io->writeln('Nothing written.');

            return Command::SUCCESS;
        }
        $applied = $tuning->apply($step);
        $io->table(['Setting', 'Read back'], array_map(static fn (string $path, mixed $value): array => [$path, json_encode($value, \JSON_THROW_ON_ERROR)], array_keys($applied), $applied));

        return Command::SUCCESS;
    }

    /**
     * @param list<string>           $args
     * @param \Closure(string): void $progress
     */
    private static function verify(Tuning $tuning, array $args, SymfonyStyle $io, \Closure $progress): int
    {
        $step = $args[0] ?? throw new \InvalidArgumentException('verify takes a step, e.g. verify align.');
        $verify = $tuning->verify($step, $progress);
        $io->writeln(\sprintf('The measurement deviates from the prediction by at most %.2f dB, %.2f dB RMS, inside the range, after an offset of %+.2f dB.', $verify['max'], $verify['rms'], $verify['offset']));
        $verdict = self::verdict($verify);
        if (null !== $verdict) {
            $io->writeln($verdict);
        }

        return Command::SUCCESS;
    }

    /**
     * The third-octave verdict of Tuning::verify() as a sentence, null without one (fewer than two bands in range).
     * It informs only: the exit code stays SUCCESS and revert stays the user's call.
     *
     * @param array<string, mixed> $verify
     */
    public static function verdict(array $verify): ?string
    {
        if (!\is_bool($verify['pass'] ?? null)) {
            return null;
        }
        $worst = null;
        foreach ((array) $verify['bands'] as $band) {
            if ($band['label'] === $verify['worst']) {
                $worst = abs((float) $band['deviation']);
            }
        }

        return $verify['pass']
            ? \sprintf('Pass: every third-octave band within %s dB of the prediction (worst %.2f dB at %s).', $verify['limit'], $worst, $verify['worst'])
            : \sprintf('Fail at %s: %.2f dB off, limit %s dB.', $verify['worst'], $worst, $verify['limit']);
    }

    private static function revert(Tuning $tuning, SymfonyStyle $io): int
    {
        $changes = $tuning->revert();
        if ([] === $changes) {
            $io->writeln('Nothing to revert, every changed setting holds its backup value.');
        } else {
            self::changes($changes, $io);
            $io->success('Reverted to the backup.');
        }

        return Command::SUCCESS;
    }

    private static function status(Tuning $tuning, SymfonyStyle $io): int
    {
        $session = $tuning->session();
        if (null === $session) {
            $io->writeln('No tuning session.');

            return Command::SUCCESS;
        }
        $io->writeln(json_encode(['id' => $session->id, 'rig' => $session->rig, 'groups' => $session->groups, 'backup' => $session->backup, 'touched' => $session->touched, 'steps' => array_map(
            static fn (array $step): array => ['takes' => \count($step['takes']), 'proposal' => null !== $step['proposal'], 'applied' => $step['applied'], 'verify' => null === $step['verify'] ? null : ['max' => $step['verify']['max'] ?? null, 'rms' => $step['verify']['rms'] ?? null]],
            $session->steps,
        )], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }

    private static function discard(Tuning $tuning, SymfonyStyle $io): int
    {
        $tuning->discard();
        $io->writeln('Session discarded.');

        return Command::SUCCESS;
    }

    /**
     * @param array<mixed> $changes
     */
    private static function changes(array $changes, SymfonyStyle $io): void
    {
        $io->table(['Setting', 'From', 'To'], array_map(static fn (mixed $change): array => [
            (string) ($change['path'] ?? ''),
            json_encode($change['before'] ?? null, \JSON_THROW_ON_ERROR),
            json_encode($change['after'] ?? null, \JSON_THROW_ON_ERROR),
        ], array_values(array_filter($changes, 'is_array'))));
    }

    /**
     * The rig configuration of the options, see RigFactory::create().
     *
     * @return array<string, mixed>
     */
    private static function rig(InputInterface $input): array
    {
        $names = static function (array $map): array {
            $named = [];
            foreach ($map as $channel => $number) {
                $named[Channel::name($channel)] = $number;
            }

            return $named;
        };
        if ('device' === self::optional($input, 'rig')) {
            return [
                'rig' => 'device',
                'capture' => (string) self::optional($input, 'device'),
                'mic_channel' => self::integer($input, 'mic-channel'),
                'mic_map' => null === ($value = self::optional($input, 'mic-map')) ? [] : self::micMap($value),
                'reference_input' => self::integer($input, 'reference-input'),
                'reference_output' => Channel::name(Channel::parse((string) self::optional($input, 'reference-output'))),
                'trim' => self::number($input, 'trim'),
            ] + self::dsps($input);
        }

        return [
            'rig' => (string) self::optional($input, 'rig'),
            'playback' => (string) self::optional($input, 'playback'),
            'capture' => (string) self::optional($input, 'device'),
            'mic_channel' => self::integer($input, 'mic-channel'),
            'map' => $names(Channel::map((string) self::optional($input, 'map'))),
            'level' => self::number($input, 'level'),
            'periods' => self::integer($input, 'periods'),
            'seed' => null === self::optional($input, 'seed') ? null : self::integer($input, 'seed'),
            'period' => self::integer($input, 'period'),
        ];
    }

    /**
     * "out5:7,dsp2:out1:8" as output name => interface input, see Dsp.
     *
     * @return array<string, int>
     */
    private static function micMap(string $value): array
    {
        $map = [];
        foreach (explode(',', $value) as $pair) {
            if (!preg_match('/^\s*((?:dsp\d+:)?out[1-8]):(\d+)\s*$/i', $pair, $m) || (int) $m[2] < 1 || (int) $m[2] > 64) {
                throw new \InvalidArgumentException(\sprintf('--mic-map takes pairs such as out1:1 or dsp2:out1:7, got "%s".', $pair));
            }
            $map[Dsp::name(Dsp::parse($m[1]))] = (int) $m[2];
        }

        return $map;
    }

    /**
     * The further DSPs of --dsp, see DspSet::fromRig() and RigFactory::create().
     *
     * @return array{dsps?: list<array{socket: string, reference_input: int, reference_output: string}>}
     */
    private static function dsps(InputInterface $input): array
    {
        $dsps = [];
        foreach ((array) $input->getOption('dsp') as $value) {
            $parts = array_map('trim', explode(',', \is_string($value) ? $value : ''));
            if (\count($parts) < 2 || \count($parts) > 3 || '' === $parts[0] || !ctype_digit($parts[1])) {
                throw new \InvalidArgumentException(\sprintf('--dsp takes <socket>,<reference input>[,<reference output>], e.g. var/bridge-rack2.sock,8,out7, got "%s".', \is_string($value) ? $value : ''));
            }
            $dsps[] = [
                'socket' => $parts[0],
                'reference_input' => (int) $parts[1],
                'reference_output' => Channel::name(Channel::parse($parts[2] ?? DeviceRig::REFERENCE_OUTPUT)),
            ];
        }

        return [] === $dsps ? [] : ['dsps' => $dsps];
    }

    private static function report(TakeSet $set, SymfonyStyle $io): void
    {
        $io->table(['Shot', 'Delay vs shot 1', 'Polarity', 'Coherent', 'γ²', 'RMS'], array_map(static fn (int $k, Shot $shot): array => [
            $shot->label,
            null === ($ms = $set->relativeDelayMs($k)) ? \sprintf('no clear peak (lag %d)', $set->transfers[$k]->lag) : \sprintf('%+.3f ms, %+.2f samples', $ms, $ms * 48),
            $set->transfers[$k]->polarity->value,
            null === ($range = $set->transfers[$k]->coherentRange()) ? 'nowhere' : $range['from'].' to '.$range['to'],
            \sprintf('%.2f', $range['coherence'] ?? $set->transfers[$k]->meanCoherence()),
            \sprintf('%.1f dBFS', $set->levels[$k]->rms),
        ], array_keys($set->shots), $set->shots));
        $rows = [];
        foreach ($set->transfers[0]->bands as $i => $band) {
            $rows[] = [$band['label'], ...array_map(static fn (Transfer $t): string => $t->bands[$i]['db'] <= Levels::FLOOR ? '–' : \sprintf('%+.1f', $t->bands[$i]['db']), $set->transfers)];
        }
        $io->writeln('|H| per third octave in dB:');
        $io->table(['Band', ...array_map(static fn (Shot $shot): string => $shot->label, $set->shots)], $rows);
        if ([] !== $set->warnings) {
            $io->warning($set->warnings);
        }
    }

    private static function optional(InputInterface $input, string $option): ?string
    {
        $value = $input->getOption($option);

        return \is_string($value) && '' !== $value ? $value : null;
    }

    private static function whole(InputInterface $input, string $option): int
    {
        $value = self::optional($input, $option);
        if (null === $value || !ctype_digit($value)) {
            throw new \InvalidArgumentException(\sprintf('--%s must be a whole number.', $option));
        }

        return (int) $value;
    }

    private static function number(InputInterface $input, string $option): float
    {
        $value = self::optional($input, $option);
        if (null === $value || !is_numeric($value)) {
            throw new \InvalidArgumentException(\sprintf('--%s must be a number.', $option));
        }

        return (float) $value;
    }

    private static function integer(InputInterface $input, string $option): int
    {
        $value = self::optional($input, $option);
        if (null === $value || !preg_match('/^\d+$/', $value) || (int) $value < 1) {
            throw new \InvalidArgumentException(\sprintf('--%s must be a whole number from 1.', $option));
        }

        return (int) $value;
    }
}
