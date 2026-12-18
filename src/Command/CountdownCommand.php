<?php

namespace App\Command;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Countdown\CountdownFactory;
use App\Countdown\CountdownOptions;
use App\Countdown\CountdownSettings;
use App\Measurement\Interrupt;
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
 * The countdown of the editor's settings on its own, for scripts that run several takes in a row such as
 * tools/hall/take-ways.sh: "start" counts down before the first take, "end" plays the end chimes after the last
 * when they are on, "test" plays the countdown once even with a lead of 0. The editor's overlay shows the takes as
 * recording from "start" until "end"; --name names them there. Its Cancel stops "start", and later the take of
 * any sdwa5-dsp:measure or sdwa5-dsp:tune that runs meanwhile, so the script stops on its failed take. "show" prints the stored settings and
 * "set <key>=<value>…" stores some of them. The countdown options override the stored settings for one call.
 */
#[AsCommand('sdwa5-dsp:countdown', 'Chimes before and after takes: play the countdown, the end chimes or a test, show or set the settings')]
final class CountdownCommand extends Command implements SignalableCommandInterface
{
    private readonly Interrupt $interrupt;

    public function __construct(
        private readonly CountdownFactory $countdowns,
        #[Autowire('%sdwa5_dsp.bridge_socket%')]
        private readonly string $defaultSocket,
    ) {
        parent::__construct();
        $this->interrupt = new Interrupt();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, 'start, end, test, show or set')
            ->addArgument('values', InputArgument::IS_ARRAY, 'set: <setting>=<value> pairs, e.g. lead=30 gaps=15,8,4,2,1 via=pa outputs=out1,out2 trim=-30 sine=1000 loud=0 quiet=-6 speech=off end=on playback=default')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'start: the name of the takes in the editor overlay', '')
            ->addOption('socket', 's', InputOption::VALUE_REQUIRED, 'Bridge socket (default: $SDWA5_DSP_BRIDGE_SOCKET or var/bridge.sock)');
        CountdownOptions::configure($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $action = $input->getArgument('action');
            if ('set' === $action) {
                return $this->set($input, $io);
            }
            $settings = $this->countdowns->settings()->with(CountdownOptions::overrides($input));
            if ('show' === $action) {
                $io->table(['Setting', 'Value'], array_map(
                    static fn (string $key, mixed $value): array => [$key, \is_array($value) ? implode(',', $value) : json_encode($value, \JSON_THROW_ON_ERROR)],
                    array_keys($settings->toArray()), $settings->toArray(),
                ));
                $io->writeln(\sprintf('Stored in %s. Speech %s.', $this->countdowns->file(), $this->countdowns->speechAvailable() ? 'is available' : 'needs espeak-ng or spd-say'));

                return Command::SUCCESS;
            }
            $bridge = new BridgeClient((string) ($input->getOption('socket') ?? $this->defaultSocket));
            $player = $this->countdowns->create($bridge, $settings, $this->interrupt, static fn (string $line) => $io->writeln($line));
            switch ($action) {
                case 'start':
                    $player->start((string) $input->getOption('name'), null, true);
                    if (0 === $settings->lead) {
                        $io->writeln('The lead is 0, so no countdown played.');
                    }
                    break;
                case 'test':
                    $player->test();
                    break;
                case 'end':
                    if (!$settings->end) {
                        $io->writeln('The end chimes are off.');
                    }

                    // A script's end call stands for the takes it ran, so it needs no start() of its own
                    return $player->end(true) ? Command::SUCCESS : Command::FAILURE;
                default:
                    throw new \InvalidArgumentException(\sprintf('Unknown action "%s", expected start, end, test, show or set.', \is_string($action) ? $action : ''));
            }

            return Command::SUCCESS;
        } catch (BridgeException|\RuntimeException|\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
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

    private function set(InputInterface $input, SymfonyStyle $io): int
    {
        $values = [];
        foreach ((array) $input->getArgument('values') as $pair) {
            if (!\is_string($pair) || !preg_match('/^([a-z]+)=(.*)$/', $pair, $m)) {
                throw new \InvalidArgumentException(\sprintf('set takes <setting>=<value> pairs such as lead=30, got "%s".', \is_string($pair) ? $pair : ''));
            }
            $values[$m[1]] = $m[2];
        }
        if ([] === $values) {
            throw new \InvalidArgumentException(\sprintf('Name at least one setting: %s.', implode(', ', array_keys((new CountdownSettings())->toArray()))));
        }
        $settings = $this->countdowns->settings()->with($values);
        $this->countdowns->save($settings);
        $io->writeln(\sprintf('Saved %s to %s.', implode(', ', array_keys($values)), $this->countdowns->file()));

        return Command::SUCCESS;
    }
}
