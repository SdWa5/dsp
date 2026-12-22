<?php

namespace App\Command;

use App\Bridge\BridgeClient;
use App\Dcx\Dcx;
use App\Dcx\DcxPort;
use App\Event\PreEventCheck;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The pre-event check of the editor's Event page on the console. It changes nothing and exits 1 when a line fails.
 */
#[AsCommand('sdwa5-dsp:pre-event', 'Check both devices and the board before an event, read only')]
final class PreEventCommand extends Command
{
    public function __construct(
        private readonly PreEventCheck $check,
        private readonly DcxPort $port,
        #[Autowire('%sdwa5_dsp.bridge_socket%')]
        private readonly string $defaultSocket,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('matrix', InputArgument::REQUIRED, 'Preset of the 8x8 in files/presets/, such as 2026-12-18-hall-tuned')
            ->addArgument('dcx', InputArgument::REQUIRED, 'Preset of the DCX2496 there')
            ->addOption('expect-version', null, InputOption::VALUE_REQUIRED, 'The version that should run')
            ->addOption('socket', 's', InputOption::VALUE_REQUIRED, 'Bridge socket (default: $SDWA5_DSP_BRIDGE_SOCKET or var/bridge.sock)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $socket = $input->getOption('socket');
        $version = $input->getOption('expect-version');
        $bridge = new BridgeClient(\is_string($socket) && '' !== $socket ? $socket : $this->defaultSocket);
        try {
            $lines = $this->port->with(fn (Dcx $dcx): array => $this->check->run(
                $bridge,
                $dcx,
                (string) $input->getArgument('matrix'),
                (string) $input->getArgument('dcx'),
                \is_string($version) ? $version : null,
                null,
            ));
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $failed = false;
        foreach ($lines as ['key' => $key, 'ok' => $ok, 'text' => $text]) {
            $failed = $failed || false === $ok;
            $output->writeln(\sprintf('%s %-8s %s', match ($ok) {
                true => '<info>✓</info>',
                false => '<error>✗</error>',
                null => '–',
            }, $key, $text));
            if ('restore' === $key && false === $ok) {
                $output->writeln('           Put it back: bin/console sdwa5-dsp:measure --restore');
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
