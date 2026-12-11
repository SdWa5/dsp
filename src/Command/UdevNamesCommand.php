<?php

namespace App\Command;

use App\Transport\HidrawLocator;
use App\Transport\UdevNames;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * Lists the connected 8x8 with the ID_PATH of their USB port, and writes the udev rule that names them by port
 * (UdevNames). It installs nothing: the rule file is copied to /etc/udev/rules.d/ by hand.
 */
#[AsCommand('sdwa5-dsp:udev-names', 'Name each 8x8 by its USB port: list ports, write the udev rule')]
final class UdevNamesCommand extends Command
{
    /**
     * @param \Closure(string): string|null $properties `udevadm info -q property -n` of a device node
     */
    public function __construct(
        private readonly HidrawLocator $locator = new HidrawLocator(),
        private readonly ?\Closure $properties = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('names', InputArgument::IS_ARRAY, 'name=<ID_PATH or /dev/hidrawN>, e.g. rack1=/dev/hidraw0 rack2=platform-xhci-hcd.0.auto-usb-0:1.2:1.0')
            ->addOption('write', 'w', InputOption::VALUE_REQUIRED, 'Write the rule file here instead of printing it, e.g. udev/'.UdevNames::FILE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $pairs = (array) $input->getArgument('names');
        try {
            if ([] === $pairs) {
                $rows = array_map(fn (string $node): array => [$node, $this->idPath($node) ?? '?'], $this->locator->find());
                if ([] === $rows) {
                    $io->warning('No 8x8 connected.');

                    return Command::SUCCESS;
                }
                $io->table(['Node', 'ID_PATH'], $rows);
                $io->writeln('Name them: bin/console sdwa5-dsp:udev-names rack1=<node or ID_PATH> … --write=udev/'.UdevNames::FILE);

                return Command::SUCCESS;
            }
            $names = [];
            foreach ($pairs as $pair) {
                if (!preg_match('/^([^=]+)=(.+)$/', (string) $pair, $m)) {
                    throw new \InvalidArgumentException(\sprintf('Expected name=<ID_PATH or /dev/hidrawN>, got "%s".', $pair));
                }
                $names[$m[1]] = str_starts_with($m[2], '/')
                    ? ($this->idPath($m[2]) ?? throw new \InvalidArgumentException(\sprintf('%s has no ID_PATH.', $m[2])))
                    : $m[2];
            }
            $rules = UdevNames::rules($names);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $file = $input->getOption('write');
        if (!\is_string($file)) {
            $output->write($rules);

            return Command::SUCCESS;
        }
        if (false === @file_put_contents($file, $rules)) {
            $io->error(\sprintf('Cannot write "%s".', $file));

            return Command::FAILURE;
        }
        $io->success(\sprintf('Wrote %s; install it with: sudo install -m 644 %s /etc/udev/rules.d/', $file, $file));

        return Command::SUCCESS;
    }

    private function idPath(string $node): ?string
    {
        if (null !== $this->properties) {
            return UdevNames::idPath(($this->properties)($node));
        }
        $udevadm = new Process(['udevadm', 'info', '-q', 'property', '-n', $node]);
        $udevadm->run();

        return $udevadm->isSuccessful() ? UdevNames::idPath($udevadm->getOutput()) : null;
    }
}
