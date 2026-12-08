<?php

namespace App\Command;

use App\Tuning\RigGeometry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Prints the measured geometry of a tuning rig with its uncertainty, the missing readings, the derived values with
 * propagated uncertainty and the consistency checks (see RigGeometry). Exits 1 when a check fails, so a reading
 * that contradicts the others stops a script before it is used.
 */
#[AsCommand('sdwa5-dsp:rig-geometry', 'Show a rig\'s measured geometry, derived values with uncertainty and consistency checks')]
final class RigGeometryCommand extends Command
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::OPTIONAL, 'Geometry JSON file', 'tests/fixtures/home-bose/geometry.json')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print measured, missing, derived and checks as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = (string) $input->getArgument('file');
        $path = str_starts_with($file, '/') ? $file : $this->projectDir.'/'.$file;
        $geometry = RigGeometry::fromFile($path);
        $derived = $geometry->derived();
        $checks = $geometry->checks();
        $failed = array_filter($checks, static fn (array $c): bool => !$c['ok']);

        if ($input->getOption('json')) {
            $output->writeln(json_encode([
                'rig' => $geometry->rig,
                'measured' => $geometry->measured,
                'missing' => $geometry->missing(),
                'derived' => $derived,
                'checks' => $checks,
            ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));

            return [] === $failed ? Command::SUCCESS : Command::FAILURE;
        }

        $io = new SymfonyStyle($input, $output);
        $io->title(\sprintf('Rig geometry %s', $geometry->rig));

        $io->section('Measured');
        $io->table(['Reading', 'Value', 'Basis', 'How'], array_map(
            static fn (string $key, array $m): array => [
                $key,
                null === $m['value'] ? 'missing' : self::format($m['value'], $m['uncertainty']),
                $m['basis'],
                $m['how'],
            ],
            array_keys($geometry->measured),
            $geometry->measured,
        ));

        if ([] !== $geometry->assumptions) {
            $io->section('Assumptions');
            $io->listing($geometry->assumptions);
        }

        $io->section('Derived (± one standard deviation)');
        $io->table(['Value', 'Result', 'Unit', 'Formula'], array_map(
            static fn (array $d): array => [$d['name'], self::format($d['value'], $d['uncertainty']), $d['unit'], $d['formula']],
            $derived,
        ));

        if ([] !== $geometry->missing()) {
            $io->note(\sprintf('Missing readings, their derived values are left out: %s', implode(', ', $geometry->missing())));
        }

        $io->section('Checks');
        $io->table(['Check', 'Difference', 'Limit', 'Result'], array_map(
            static fn (array $c): array => [$c['name'], \sprintf('%.2f', $c['difference']), \sprintf('±%.2f', $c['limit']), $c['ok'] ? 'ok' : 'FAIL'],
            $checks,
        ));

        if ([] !== $failed) {
            $io->error('A check failed: one of its readings is wrong. Measure it again before using the derived values.');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * A value with its uncertainty, rounded to the uncertainty's first significant digit.
     */
    public static function format(float $value, float $uncertainty): string
    {
        $decimals = $uncertainty > 0 ? max(0, min(3, (int) -floor(log10($uncertainty)))) : 2;

        return \sprintf('%.*f ± %.*f', $decimals, $value, $decimals, $uncertainty);
    }
}
