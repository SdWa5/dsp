<?php

namespace App\Command;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Preset\MatrixPreset;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes a dump of the 8x8 (sdwa5-dsp:dump, files/presets/*.bin) through the running bridge and reads it back, as the
 * editor's Event page does. It saves the state before the write to var/presets/ and prints the undo command.
 */
#[AsCommand('sdwa5-dsp:apply', 'Write a dump to the 8x8 through the bridge and read it back')]
final class ApplyCommand extends Command
{
    public function __construct(
        private readonly MatrixPreset $preset,
        #[Autowire('%sdwa5_dsp.bridge_socket%')]
        private readonly string $defaultSocket,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'The dump, such as files/presets/2026-12-18-hall-tuned.bin')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Write without asking')
            ->addOption('socket', 's', InputOption::VALUE_REQUIRED, 'Bridge socket (default: $SDWA5_DSP_BRIDGE_SOCKET or var/bridge.sock)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $socket = $input->getOption('socket');
        $bridge = new BridgeClient(\is_string($socket) && '' !== $socket ? $socket : $this->defaultSocket);
        $file = (string) $input->getArgument('file');
        $backup = null;
        try {
            if (!is_file($file)) {
                throw new \InvalidArgumentException(\sprintf('There is no file %s.', $file));
            }
            $dump = (string) file_get_contents($file);
            $differences = $this->preset->compare($bridge, $dump);
            if ([] === $differences) {
                $io->success('The 8x8 already holds that state.');

                return Command::SUCCESS;
            }
            $io->listing($differences);
            if (!$input->getOption('yes') && !$io->confirm(\sprintf('Write the file to the 8x8, which differs in %d place(s)? Every output is muted meanwhile.', \count($differences)), false)) {
                $io->warning('Nothing written.');

                return Command::FAILURE;
            }
            $remaining = $this->preset->apply($bridge, $dump, $backup)['differences'];
        } catch (BridgeException|\InvalidArgumentException|\LengthException|\RuntimeException $e) {
            $io->error($e->getMessage());
            self::undo($io, $backup);

            return Command::FAILURE;
        }
        self::undo($io, $backup);
        if ([] !== $remaining) {
            $io->error('The 8x8 did not take everything, outputs may stay muted. Still different:');
            $io->listing($remaining);

            return Command::FAILURE;
        }
        $io->success('Wrote the file and read it back without a difference.');

        return Command::SUCCESS;
    }

    private static function undo(SymfonyStyle $io, ?string $backup): void
    {
        if (null !== $backup) {
            $io->writeln(\sprintf('Undo: bin/console sdwa5-dsp:apply %s', escapeshellarg($backup)));
        }
    }
}
