<?php

namespace App\Command;

use App\Dcx\Dcx;
use App\Dcx\DcxException;
use App\Dcx\DcxFile;
use App\Dcx\DcxPlan;
use App\Dcx\DcxSheet;
use App\Dcx\DcxWriter;
use App\Dcx\SerialPort;
use App\Dcx\TtyPort;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Remote control of a Behringer DCX2496 over RS-232 (docs/automation.md "DCX2496").
 *
 * search and ping find the device, state reads it back (twice, byte-equal) and can save it, set writes values by
 * path (out2.gain=-3, out1.mute=on, out2.eq2.frequency=12000) and restore writes a saved state back. Every write
 * saves the state before it to var/dcx/ first and prints the undo command for this port and id before it writes,
 * so a failed write still leaves the way back; it reads back afterwards and asks before writing unless --yes.
 * restore refuses a file saved from another port or id unless --any-target, and writes only the difference that
 * was shown: a device changed since then is refused.
 */
#[AsCommand('sdwa5-dsp:dcx', 'Read and set a DCX2496 over RS-232: search, ping, state, set, restore')]
final class DcxCommand extends Command
{
    /**
     * @param \Closure(string): SerialPort|null $ports opens a port by device path, TtyPort by default
     */
    public function __construct(
        private readonly DcxWriter $writer,
        private readonly ?\Closure $ports = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, 'search, ping, state, set or restore')
            ->addArgument('values', InputArgument::IS_ARRAY, 'set: path=value pairs (out2.gain=-3); restore: the saved file')
            ->addOption('port', 'p', InputOption::VALUE_REQUIRED, 'Serial device (default: $SDWA5_DSP_DCX_PORT or /dev/ttyUSB0)')
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'Device id set on the DCX2496', '0')
            ->addOption('save', 's', InputOption::VALUE_REQUIRED, 'state: save the readback to this file')
            ->addOption('json', null, InputOption::VALUE_NONE, 'state: print every value as JSON')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Write without asking')
            ->addOption('any-target', null, InputOption::VALUE_NONE, 'restore: write a file saved from another port or device id');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $device = (string) ($input->getOption('port') ?? TtyPort::configured());
        $port = null !== $this->ports ? ($this->ports)($device) : new TtyPort($device, TtyPort::lockDirectory());
        $dcx = new Dcx($port, (int) $input->getOption('id'));
        try {
            return match ($input->getArgument('action')) {
                'search' => $this->search($dcx, $io),
                'ping' => $this->ping($dcx, $io),
                'state' => $this->state($dcx, $input, $io),
                'set' => $this->set($dcx, $input, $io),
                'restore' => $this->restore($dcx, $input, $io),
                default => throw new \InvalidArgumentException('Unknown action, expected search, ping, state, set or restore.'),
            };
        } catch (DcxException|\InvalidArgumentException|\OutOfRangeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        } finally {
            $port->close();
        }
    }

    private function search(Dcx $dcx, SymfonyStyle $io): int
    {
        $devices = $dcx->search();
        if ([] === $devices) {
            $io->error(\sprintf('No DCX2496 answered on %s. Check the cable (null modem?), 38400 baud and that no other program holds the port.', $dcx->port()->describe()));

            return Command::FAILURE;
        }
        $io->table(['Id', 'Firmware', 'Name'], array_map(static fn (array $d): array => [$d['id'], $d['version'], $d['name']], $devices));

        return Command::SUCCESS;
    }

    private function ping(Dcx $dcx, SymfonyStyle $io): int
    {
        $levels = $dcx->ping();
        $rows = [];
        foreach (['inputs' => 'In ', 'outputs' => 'Out'] as $group => $label) {
            foreach ($levels[$group] as $name => $meter) {
                $rows[] = [$label.$name, null === $meter['level'] ? '—' : $meter['level'].' dB', $meter['limited'] ? 'limit' : ''];
            }
        }
        $io->table(['Channel', 'Level', ''], $rows);

        return Command::SUCCESS;
    }

    private function state(Dcx $dcx, InputInterface $input, SymfonyStyle $io): int
    {
        $state = $dcx->read();
        if (\is_string($file = $input->getOption('save'))) {
            DcxFile::save($state, $dcx, $file);
            $io->note(\sprintf('Saved to %s (sha256 %s).', $file, $state->hash()));
        }
        if ($input->getOption('json')) {
            $io->writeln((string) json_encode($state->toArray(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }
        // The editor's DCX2496 page shows the same strings (DcxSheet)
        $columns = ['output' => 'Output', 'source' => 'Source', 'gain' => 'Gain', 'mute' => 'Mute', 'polarity' => 'Polarity', 'delay' => 'Delay', 'hpf' => 'HPF', 'lpf' => 'LPF', 'eq' => 'EQ'];
        $rows = array_map(
            static fn (array $out): array => array_map(static fn (string $key): string => DcxSheet::summary($out[$key]), array_keys($columns)),
            DcxSheet::of($state->toArray())['outputs'],
        );
        $io->table(array_values($columns), $rows);
        $io->writeln(\sprintf('sha256 %s', $state->hash()));

        return Command::SUCCESS;
    }

    private function set(Dcx $dcx, InputInterface $input, SymfonyStyle $io): int
    {
        $plan = $this->writer->values($dcx, (array) $input->getArgument('values'));
        if ([] !== $plan->changes && [] !== $links = $plan->links()) {
            $io->note(\sprintf('On: %s. Linked ways get the same value, listed below. The partner of a crossover frequency stays as it is unless you name it too.', implode(', ', $links)));
        }

        return $this->apply($dcx, $plan, $input, $io);
    }

    private function restore(Dcx $dcx, InputInterface $input, SymfonyStyle $io): int
    {
        $file = (string) (((array) $input->getArgument('values'))[0] ?? throw new \InvalidArgumentException('Name the saved file.'));

        return $this->apply($dcx, $this->writer->file($dcx, $file, (bool) $input->getOption('any-target')), $input, $io);
    }

    private function apply(Dcx $dcx, DcxPlan $plan, InputInterface $input, SymfonyStyle $io): int
    {
        if ([] === $plan->changes) {
            $io->success('The DCX2496 already holds that state.');

            return Command::SUCCESS;
        }
        $io->table(['Path', 'Now', 'Write'], array_map(array_values(...), $plan->rows()));
        if (!$input->getOption('yes') && !$io->confirm(\sprintf('Write %d value(s) to the DCX2496 on %s? Every playing output is muted for ca. 5 s.', \count($plan->changes), $dcx->port()->describe()), false)) {
            $io->warning('Nothing written.');

            return Command::FAILURE;
        }
        $io->writeln(\sprintf('Saved the state before the write. Undo: %s', self::undo($dcx, $this->writer->backup($dcx, $plan))));
        $state = $dcx->restore($plan->target, $plan->current)['state'];
        $io->success(\sprintf('Wrote and read back %d value(s), now sha256 %s.', \count($plan->changes), $state->hash()));

        return Command::SUCCESS;
    }

    /**
     * The command that writes $backup back to this very device, quoted for a shell.
     */
    public static function undo(Dcx $dcx, string $backup): string
    {
        return \sprintf('bin/console sdwa5-dsp:dcx restore %s --port=%s --id=%d', escapeshellarg($backup), escapeshellarg($dcx->port()->describe()), $dcx->id());
    }
}
