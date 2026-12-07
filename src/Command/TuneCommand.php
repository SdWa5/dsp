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
use App\Tuning\LaptopRig;
use App\Tuning\Settle;
use App\Tuning\Shot;
use App\Tuning\TakeSet;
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
 * delays, polarity and response differences between the shots of one take.
 *
 * "set" writes raw state values through the bridge's guarded history op, e.g. outputs.1.phase=true. It refuses
 * when a value changed between its read and the write.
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
            ->addArgument('action', InputArgument::REQUIRED, 'take or set')
            ->addArgument('args', InputArgument::IS_ARRAY, 'take: shots, each a comma list of outputs such as out1,out2. set: <path>=<value> pairs such as outputs.1.phase=true')
            ->addOption('rig', null, InputOption::VALUE_REQUIRED, 'Rig of a take: laptop', 'laptop')
            ->addOption('playback', null, InputOption::VALUE_REQUIRED, 'ALSA playback device of the laptop rig', 'default')
            ->addOption('device', 'd', InputOption::VALUE_REQUIRED, 'ALSA capture device', $this->recorders->defaultDevice())
            ->addOption('mic-channel', null, InputOption::VALUE_REQUIRED, 'Captured channel of the mic (1-based)', '1')
            ->addOption('map', null, InputOption::VALUE_REQUIRED, 'Laptop rig: DSP outputs to laptop playback channels', 'out1:1,out2:2')
            ->addOption('level', null, InputOption::VALUE_REQUIRED, 'Laptop rig: excitation level in dBFS RMS', '-20')
            ->addOption('periods', null, InputOption::VALUE_REQUIRED, 'Laptop rig: analysed periods of 1.37 s per shot', '3')
            ->addOption('seed', null, InputOption::VALUE_REQUIRED, 'Laptop rig: seed of the excitation', '1')
            ->addOption('save', null, InputOption::VALUE_REQUIRED, 'Base name of the take files in --dir (default: take-<time>)')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Directory for takes (default: var/tuning)')
            ->addOption('socket', 's', InputOption::VALUE_REQUIRED, 'Bridge socket (default: $SDWA5_DSP_BRIDGE_SOCKET or var/bridge.sock)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Jit::enable();
        $io = new SymfonyStyle($input, $output);
        $bridge = new BridgeClient(self::optional($input, 'socket') ?? $this->defaultSocket);
        /** @var list<string> $args */
        $args = $input->getArgument('args');
        try {
            return match ($input->getArgument('action')) {
                'take' => $this->take($bridge, $args, $input, $io),
                'set' => self::set($bridge, $args, $io),
                default => throw new \InvalidArgumentException(\sprintf('Unknown action "%s", expected take or set.', $input->getArgument('action'))),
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
        if ('laptop' !== $input->getOption('rig')) {
            throw new \InvalidArgumentException('--rig takes laptop.');
        }
        $shots = array_map(Shot::parse(...), $args);
        $name = self::optional($input, 'save') ?? 'take-'.date('Ymd-His');
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
            throw new \InvalidArgumentException('--save takes a file name without a directory, of letters, digits, dot, dash and underscore.');
        }
        $rig = new LaptopRig(
            $bridge,
            $this->duplex->interruptible($this->interrupt),
            self::optional($input, 'dir') ?? $this->defaultDirectory,
            (string) self::optional($input, 'playback'),
            (string) self::optional($input, 'device'),
            self::integer($input, 'mic-channel'),
            self::map((string) self::optional($input, 'map')),
            self::number($input, 'level'),
            self::integer($input, 'periods'),
            self::integer($input, 'seed'),
        );
        $set = $rig->take($shots, $name, static fn (string $line) => $io->writeln($line));
        self::report($set, $io);
        $io->writeln(\sprintf('Saved %s.', $set->files['json']));

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $args
     */
    private static function set(BridgeClient $bridge, array $args, SymfonyStyle $io): int
    {
        if ([] === $args) {
            throw new \InvalidArgumentException('Name at least one <path>=<value>, e.g. outputs.1.phase=true.');
        }
        $after = [];
        foreach ($args as $arg) {
            if (!preg_match('/^([a-z_]+(?:\.[a-z0-9_]+)+)=(.*)$/', $arg, $m)) {
                throw new \InvalidArgumentException(\sprintf('"%s" is no <path>=<value>.', $arg));
            }
            // A repeated path keeps its last value
            $after[$m[1]] = match (true) {
                'true' === $m[2] => true,
                'false' === $m[2] => false,
                1 === preg_match('/^-?\d+$/', $m[2]) => (int) $m[2],
                default => $m[2],
            };
        }
        $state = $bridge->request('state');
        if (!\is_array($state)) {
            throw new BridgeException('The bridge sent no device state.', 409);
        }
        $changes = HistoryPatch::changes($state, $after);
        if ([] === $changes) {
            $io->writeln('Nothing to change.');

            return Command::SUCCESS;
        }
        $bridge->request('history', ['changes' => $changes]);
        Settle::wait($bridge);
        $now = $bridge->request('state');
        $io->table(['Setting', 'Before', 'After'], array_map(static fn (array $change): array => [
            $change['path'],
            json_encode($change['before'], \JSON_THROW_ON_ERROR),
            json_encode(\is_array($now) ? HistoryPatch::get($now, $change['path']) : null, \JSON_THROW_ON_ERROR),
        ], $changes));

        return Command::SUCCESS;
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

    /**
     * "out1:1,out2:2" as DSP output channel index => laptop channel.
     *
     * @return array<int, int>
     */
    private static function map(string $value): array
    {
        $map = [];
        foreach (explode(',', $value) as $pair) {
            if (!preg_match('/^\s*(out[1-8]):([1-8])\s*$/i', $pair, $m)) {
                throw new \InvalidArgumentException(\sprintf('--map takes pairs such as out1:1, got "%s".', $pair));
            }
            $map[Channel::parse($m[1])] = (int) $m[2];
        }

        return $map;
    }

    private static function optional(InputInterface $input, string $option): ?string
    {
        $value = $input->getOption($option);

        return \is_string($value) && '' !== $value ? $value : null;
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
