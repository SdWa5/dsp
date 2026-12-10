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
use Twig\Environment;

/**
 * Prints the measured geometry of a tuning rig with its uncertainty, the missing readings, the derived values with
 * propagated uncertainty and the consistency checks (see RigGeometry). Exits 1 when a check fails, so a reading
 * that contradicts the others stops a script before it is used. With --page it also writes the mic readings and
 * every derived value as a table between the geometry-values markers of an HTML page, such as docs/home-rig.html.
 */
#[AsCommand('sdwa5-dsp:rig-geometry', 'Show a rig\'s measured geometry, derived values with uncertainty and consistency checks')]
final class RigGeometryCommand extends Command
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly Environment $twig,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::OPTIONAL, 'Geometry JSON file', 'tests/fixtures/home-bose/geometry.json')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print measured, missing, derived and checks as JSON')
            ->addOption('page', null, InputOption::VALUE_REQUIRED, 'HTML page whose geometry-values markers get the values table');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = (string) $input->getArgument('file');
        $path = str_starts_with($file, '/') ? $file : $this->projectDir.'/'.$file;
        $geometry = RigGeometry::fromFile($path);
        $derived = $geometry->derived();
        $checks = $geometry->checks();
        $failed = array_filter($checks, static fn (array $c): bool => !$c['ok']);

        $page = $input->getOption('page');
        if (\is_string($page)) {
            $this->writePage(str_starts_with($page, '/') ? $page : $this->projectDir.'/'.$page, $geometry, $file);
            $output->writeln(\sprintf('Wrote %s.', $page));
        }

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
        $decimals = self::decimals($uncertainty);

        return \sprintf('%.*f ± %.*f', $decimals, $value, $decimals, $uncertainty);
    }

    /**
     * Decimals that keep the first significant digit of the uncertainty, 0 to 3; 2 without one.
     */
    public static function decimals(float $uncertainty): int
    {
        return $uncertainty > 0 ? max(0, min(3, (int) -floor(log10($uncertainty)))) : 2;
    }

    /**
     * Replaces the text between <!-- geometry-values:start --> and <!-- geometry-values:end --> of $path with
     * the mic readings (keys mic.* and <position>_mic.*, such as notebook_mic.*) and the derived values, rounded
     * like the console table.
     *
     * @throws \RuntimeException when the page has no markers
     */
    private function writePage(string $path, RigGeometry $geometry, string $file): void
    {
        $rows = [];
        foreach ($geometry->measured as $key => $m) {
            if (preg_match('/^(\w+_)?mic\./', $key) && null !== $m['value']) {
                $rows[] = self::row($key, $m['value'], $m['uncertainty'], 'cm', $m['how']);
            }
        }
        foreach ($geometry->derived() as $d) {
            $rows[] = self::row($d['name'], $d['value'], $d['uncertainty'], $d['unit'], $d['formula']);
        }
        $block = $this->twig->render('report/_geometry_values.html.twig', ['rows' => $rows, 'file' => $file]);
        $html = (string) file_get_contents($path);
        $count = 0;
        $html = preg_replace_callback(
            '/(<!-- geometry-values:start -->).*?(<!-- geometry-values:end -->)/s',
            static fn (array $m): string => $m[1]."\n  ".trim($block)."\n  ".$m[2],
            $html,
            count: $count,
        );
        if (0 === $count || null === $html) {
            throw new \RuntimeException(\sprintf('No geometry-values markers in %s', $path));
        }
        file_put_contents($path, $html);
    }

    /**
     * @return array{name: string, value: string, sigma: string, unit: string, from: string}
     */
    private static function row(string $name, float $value, float $uncertainty, string $unit, string $from): array
    {
        $decimals = self::decimals($uncertainty);

        return [
            'name' => $name,
            'value' => str_replace('-', '−', \sprintf('%.*f', $decimals, $value)),
            'sigma' => \sprintf('%.*f', $decimals, $uncertainty),
            'unit' => $unit,
            'from' => $from,
        ];
    }
}
