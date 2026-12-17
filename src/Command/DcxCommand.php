<?php

namespace App\Command;

use App\Dcx\Dcx;
use App\Dcx\DcxException;
use App\Dcx\DcxState;
use App\Dcx\SerialPort;
use App\Dcx\TtyPort;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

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
    public const FILE_FORMAT = 'sdwa5-dsp-dcx2496';

    /**
     * @param \Closure(string): SerialPort|null $ports opens a port by device path, TtyPort by default
     */
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/dcx')]
        private readonly string $directory,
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
            $this->save($state, $dcx, $file);
            $io->note(\sprintf('Saved to %s (sha256 %s).', $file, $state->hash()));
        }
        if ($input->getOption('json')) {
            $io->writeln((string) json_encode($state->toArray(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }
        $values = $state->toArray();
        $rows = [];
        foreach ($values['outputs'] as $n => $out) {
            $rows[] = [
                'Out'.$n, $out['source'], \sprintf('%+.1f dB', $out['gain']), $out['mute'] ? 'muted' : '', $out['polarity'],
                \sprintf('%.3f ms', $out['delay_ms']),
                \sprintf('%s %s Hz', $out['highpass_filter'], $out['highpass_frequency']),
                \sprintf('%s %s Hz', $out['lowpass_filter'], $out['lowpass_frequency']),
                ($out['eq_on'] ? 'on' : 'off').' × '.$out['eq_number'],
            ];
        }
        $io->table(['Output', 'Source', 'Gain', 'Mute', 'Polarity', 'Delay', 'HPF', 'LPF', 'EQ'], $rows);
        $io->writeln(\sprintf('sha256 %s', $state->hash()));

        return Command::SUCCESS;
    }

    private function set(Dcx $dcx, InputInterface $input, SymfonyStyle $io): int
    {
        $changes = [];
        $current = $dcx->read();
        foreach ((array) $input->getArgument('values') as $pair) {
            if (!preg_match('/^([^=]+)=(.*)$/', (string) $pair, $m)) {
                throw new \InvalidArgumentException(\sprintf('Expected path=value, got "%s".', $pair));
            }
            [$channel, $param] = DcxState::address($m[1]);
            if (isset($changes[$channel.':'.$param])) {
                throw new \InvalidArgumentException(\sprintf('%s is named twice.', $m[1]));
            }
            $changes[$channel.':'.$param] = [$channel, $param, DcxState::toRaw($channel, $param, $m[2])];
        }
        if ([] === $changes) {
            throw new \InvalidArgumentException('Name at least one path=value.');
        }

        $changes = Dcx::mirrored($current, array_values($changes));
        $target = Dcx::with($current, $changes);
        if ([] !== $links = Dcx::links($target)) {
            $io->note(\sprintf('On: %s. Linked ways get the same value, listed below. The partner of a crossover frequency stays as it is unless you name it too.', implode(', ', $links)));
        }

        return $this->apply($dcx, $current, $changes, $target, $input, $io);
    }

    private function restore(Dcx $dcx, InputInterface $input, SymfonyStyle $io): int
    {
        $file = (string) (((array) $input->getArgument('values'))[0] ?? throw new \InvalidArgumentException('Name the saved file.'));
        $target = self::load($file);
        $this->checkTarget($file, $dcx, (bool) $input->getOption('any-target'));
        $current = $dcx->read();
        $changes = $current->diff($target);
        if ([] === $changes) {
            $io->success('The DCX2496 already holds that state.');

            return Command::SUCCESS;
        }

        return $this->apply($dcx, $current, $changes, $target, $input, $io);
    }

    /**
     * @param list<array{int, int, int}> $changes
     */
    private function apply(Dcx $dcx, DcxState $current, array $changes, DcxState $target, InputInterface $input, SymfonyStyle $io): int
    {
        $io->table(['Path', 'Now', 'Write'], array_map(static fn (array $c): array => [DcxState::path($c[0], $c[1]), self::show($current->value($c[0], $c[1])), self::show(DcxState::fromRaw(...$c))], $changes));
        if (!$input->getOption('yes') && !$io->confirm(\sprintf('Write %d value(s) to the DCX2496 on %s?', \count($changes), $dcx->port()->describe()), false)) {
            $io->warning('Nothing written.');

            return Command::FAILURE;
        }
        $backup = \sprintf('%s/before-%s.json', $this->directory, date('Ymd-His'));
        $this->save($current, $dcx, $backup);
        $io->writeln(\sprintf('Saved the state before the write. Undo: %s', self::undo($dcx, $backup)));
        $state = $dcx->restore($target, $current)['state'];
        $io->success(\sprintf('Wrote and read back %d value(s), now sha256 %s.', \count($changes), $state->hash()));

        return Command::SUCCESS;
    }

    /**
     * The command that writes $backup back to this very device, quoted for a shell.
     */
    public static function undo(Dcx $dcx, string $backup): string
    {
        return \sprintf('bin/console sdwa5-dsp:dcx restore %s --port=%s --id=%d', escapeshellarg($backup), escapeshellarg($dcx->port()->describe()), $dcx->id());
    }

    /**
     * Refuses a file saved from another device id or port, unless $any. A file without them, such as a tuning
     * session's per-DSP backup, passes. Ports compare by the device they resolve to.
     */
    private function checkTarget(string $file, Dcx $dcx, bool $any): void
    {
        $data = json_decode((string) file_get_contents($file), true);
        $savedId = \is_array($data) && \is_int($data['id'] ?? null) ? $data['id'] : null;
        $savedPort = \is_array($data) && \is_string($data['port'] ?? null) ? $data['port'] : null;
        $port = $dcx->port()->describe();
        $other = (null !== $savedId && $savedId !== $dcx->id())
            || (null !== $savedPort && TtyPort::lockName($savedPort) !== TtyPort::lockName($port));
        if ($other && !$any) {
            throw new \InvalidArgumentException(\sprintf('"%s" was saved from DCX2496 %s on %s, this is %d on %s. Name its --port and --id, or pass --any-target to write it here.', $file, $savedId ?? '?', $savedPort ?? '?', $dcx->id(), $port));
        }
    }

    private static function show(bool|float|string $value): string
    {
        return (string) json_encode($value);
    }

    private function save(DcxState $state, Dcx $dcx, string $file): void
    {
        $directory = \dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \InvalidArgumentException(\sprintf('Cannot create "%s".', $directory));
        }
        $saved = [
            'format' => self::FILE_FORMAT,
            'time' => date(\DATE_ATOM),
            'port' => $dcx->port()->describe(),
            'id' => $dcx->id(),
            'sha256' => $state->hash(),
            'parts' => [bin2hex($state->part(0)), bin2hex($state->part(1))],
            'values' => $state->toArray(),
        ];
        if (false === @file_put_contents($file, json_encode($saved, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR))) {
            throw new \InvalidArgumentException(\sprintf('Cannot write "%s".', $file));
        }
    }

    /**
     * A state from a file of `state --save`, a backup of a set or restore, or a tuning session's per-DSP backup
     * (device.dcx.parts). The hash is checked when the file has one.
     */
    public static function load(string $file): DcxState
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!\is_array($data)) {
            throw new \InvalidArgumentException(\sprintf('Cannot read "%s".', $file));
        }
        $dcx = \is_array($data['parts'] ?? null) ? $data : ($data['device']['dcx'] ?? null);
        $parts = \is_array($dcx) ? ($dcx['parts'] ?? null) : null;
        if (!\is_array($parts) || 2 !== \count($parts) || !ctype_xdigit((string) $parts[0]) || !ctype_xdigit((string) $parts[1])) {
            throw new \InvalidArgumentException(\sprintf('"%s" holds no DCX2496 state.', $file));
        }
        $state = new DcxState((string) hex2bin((string) $parts[0]), (string) hex2bin((string) $parts[1]));
        if (isset($dcx['sha256']) && $dcx['sha256'] !== $state->hash()) {
            throw new \InvalidArgumentException(\sprintf('"%s" is damaged: its hash does not match its parts.', $file));
        }

        return $state;
    }
}
