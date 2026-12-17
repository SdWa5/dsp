<?php

namespace App\Command;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Measurement\Duplex;
use App\Measurement\Interrupt;
use App\Measurement\Jit;
use App\Measurement\Playback;
use App\Measurement\RecorderFactory;
use App\Protocol\Channel;
use App\Tuning\Bench;
use App\Tuning\RigFactory;
use App\Tuning\Tuning;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * Runs the bench checks B0 to B6 of Bench on two loopbacks and a reference loopback, prints the report as Markdown
 * and saves it with the raw configurations in <dir>/bench-<time>/, see docs/automation.md.
 *
 * B5 crashes a real take: a child sdwa5-dsp:tune take is killed by SIGKILL during its recording, as only a
 * separate process can be. B6 runs sdwa5-dsp:filter-shapes on output A in this process.
 */
#[AsCommand('sdwa5-dsp:bench', 'Bench verification B0 to B6 of the device rig on loopbacks (needs a running bridge)')]
final class BenchCommand extends Command implements SignalableCommandInterface
{
    /** Longest wait for the crash take to write its restore file, in seconds */
    private const CRASH_START = 30.0;
    /** Seconds after the restore file at which the crash take dies: its settle of 2 s and 1 s into the recording */
    private const CRASH_AFTER = 3;

    private readonly Interrupt $interrupt;

    public function __construct(
        #[Autowire('%sdwa5_dsp.bridge_socket%')]
        private readonly string $defaultSocket,
        #[Autowire('%sdwa5_dsp.tuning_dir%')]
        private readonly string $defaultDirectory,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDirectory,
        private readonly Duplex $duplex,
        private readonly RecorderFactory $recorders = new RecorderFactory(),
    ) {
        parent::__construct();
        $this->interrupt = new Interrupt();
    }

    protected function configure(): void
    {
        $this
            ->addOption('mic-map', null, InputOption::VALUE_REQUIRED, 'Outputs A and B and the inputs that record their loopbacks; B gets the plants', 'out7:5,out5:7')
            ->addOption('reference-output', null, InputOption::VALUE_REQUIRED, 'Output that plays into the reference loopback', 'out6')
            ->addOption('reference-input', null, InputOption::VALUE_REQUIRED, 'Input of the interface that records the reference loopback', '6')
            ->addOption('device', 'd', InputOption::VALUE_REQUIRED, 'ALSA capture device', $this->recorders->defaultDevice())
            ->addOption('skip-shapes', null, InputOption::VALUE_NONE, 'Skip B6, the filter shapes (ca. 4 minutes)')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Start without asking')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Directory that gets bench-<time>/ (default: var/tuning)')
            ->addOption('socket', 's', InputOption::VALUE_REQUIRED, 'Bridge socket (default: $SDWA5_DSP_BRIDGE_SOCKET or var/bridge.sock)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Jit::enable();
        $io = new SymfonyStyle($input, $output);
        try {
            $map = Channel::map((string) $input->getOption('mic-map'), '--mic-map', 64);
            if (2 !== \count($map)) {
                throw new \InvalidArgumentException('--mic-map takes exactly two outputs, A and B, e.g. out7:5,out5:7.');
            }
            [$a, $b] = array_keys($map);
            $referenceOutput = Channel::parse((string) $input->getOption('reference-output'));
            if (!Channel::isOutput($referenceOutput) || \in_array($referenceOutput, [$a, $b], true)) {
                throw new \InvalidArgumentException('--reference-output must be a third output, e.g. out6.');
            }
            $referenceInput = (string) $input->getOption('reference-input');
            if (!preg_match('/^[1-9]\d*$/', $referenceInput)) {
                throw new \InvalidArgumentException('--reference-input must be an input of the interface, 1 or more.');
            }
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }
        $device = (string) $input->getOption('device');
        $socket = (string) ($input->getOption('socket') ?? $this->defaultSocket);
        $directory = (string) ($input->getOption('dir') ?? $this->defaultDirectory).'/bench-'.date('Ymd-His');
        $names = implode(',', array_map(static fn (int $ch, int $in): string => Channel::name($ch).':'.$in, array_keys($map), $map));
        if (!$input->getOption('yes') && !$io->confirm(\sprintf('Amplifiers off? The bench writes %s and %s and puts them back.', Channel::label($a), Channel::label($b)), false)) {
            $io->writeln('Nothing done.');

            return Command::SUCCESS;
        }

        $bridge = new BridgeClient($socket);
        $rig = [
            'rig' => 'device',
            'capture' => $device,
            'mic_channel' => $map[$a],
            'mic_map' => [Channel::name($a) => $map[$a], Channel::name($b) => $map[$b]],
            'reference_input' => (int) $referenceInput,
            'reference_output' => Channel::name($referenceOutput),
            'trim' => -20.0,
        ];
        $crash = function (string $socket, string $directory) use ($a, $map, $referenceOutput, $referenceInput, $device): void {
            $this->crash([
                Channel::name($a),
                '--rig=device',
                '--reference-output='.Channel::name($referenceOutput),
                '--reference-input='.$referenceInput,
                '--mic-channel='.$map[$a],
                '--device='.$device,
                '--dir='.$directory,
                '--save=crash',
                '--socket='.$socket,
            ], $socket, $directory);
        };
        $shapes = $input->getOption('skip-shapes') ? null : function (string $directory) use ($a, $map, $referenceOutput, $referenceInput, $device, $socket, $output): string {
            $command = $this->getApplication()?->find('sdwa5-dsp:filter-shapes') ?? throw new \RuntimeException('No application to run filter-shapes in.');
            $command = $command instanceof LazyCommand ? $command->getCommand() : $command;
            \assert($command instanceof FilterShapesCommand);
            $command->interruptWith($this->interrupt);
            $code = $command->run(new ArrayInput([
                'output' => Channel::name($a),
                '--input' => (string) $map[$a],
                '--reference-output' => Channel::name($referenceOutput),
                '--reference' => $referenceInput,
                '--cases' => 'all',
                '--device' => $device,
                '--dir' => $directory,
                '--save' => 'shapes',
                '--socket' => $socket,
            ]), $output);
            if (Command::SUCCESS !== $code) {
                throw new \RuntimeException('filter-shapes failed, see above.');
            }

            return $directory.'/shapes.json';
        };
        $tuning = new Tuning($bridge, $directory, new RigFactory($this->duplex, $this->interrupt, $this->recorders));
        $bench = new Bench($bridge, $tuning, $directory, $rig, $a, $b, $crash, $shapes, static fn (string $line) => $io->writeln($line));
        try {
            $result = $bench->run();
        } catch (BridgeException|\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $header = \sprintf('Bench %s, capture %s, mic map %s, reference %s into input %s.', date('Y-m-d H:i'), $device, $names, Channel::label($referenceOutput), $referenceInput);
        $markdown = Bench::markdown($result['rows'], $header, $result['warnings']);
        file_put_contents($directory.'/bench.md', $markdown);
        $io->writeln($markdown);
        $io->writeln(\sprintf('Saved %s/bench.md.', $directory));

        return Bench::passed($result['rows']) ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return Interrupt::signals();
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->interrupt->trigger();

        return false;
    }

    /**
     * Starts sdwa5-dsp:tune take with $arguments, waits for its restore file, kills it during the recording and
     * then its arecord, so that the capture device is free again.
     *
     * @param list<string> $arguments
     */
    private function crash(array $arguments, string $socket, string $directory): void
    {
        $process = new Process([\PHP_BINARY, 'bin/console', 'sdwa5-dsp:tune', 'take', ...$arguments], $this->projectDirectory, timeout: null);
        $process->start();
        $file = Playback::restoreFile($socket);
        $deadline = microtime(true) + self::CRASH_START;
        while (!is_file($file)) {
            if (!$process->isRunning() || microtime(true) > $deadline) {
                $process->stop(0);

                throw new \RuntimeException('The crash take never started: '.trim($process->getErrorOutput().$process->getOutput()));
            }
            usleep(100_000);
        }
        sleep(self::CRASH_AFTER);
        $process->signal(\SIGKILL);
        // Exit 1: no arecord left, which is fine
        (new Process(['pkill', '-KILL', '-f', '--', preg_quote($directory.'/crash-')]))->run();
        $process->wait();
    }
}
