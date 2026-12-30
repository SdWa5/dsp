<?php

declare(strict_types=1);

namespace App\Command;

use App\Docs\SpeakerGraphs;
use App\Stack\StackCharts;
use App\Tuning\Report\Hall\HallHires;
use App\Tuning\Report\Hall\HallParamChecks;
use App\Tuning\Report\Hall\HallTakes;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes the graphs of the speaker pages in SdWa5/3d as SVG files, see SpeakerGraphs. The pages name them by their
 * address below https://sdwa5.org/docs/dsp/speakers/.
 */
#[AsCommand('sdwa5-dsp:speaker-graphs', 'Draw the graphs of the speaker pages in SdWa5/3d')]
final class SpeakerGraphsCommand extends Command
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
            ->addArgument('base', InputArgument::REQUIRED, 'Preset pair without extension')
            ->addArgument('takes', InputArgument::REQUIRED, 'Folder with the takes, the fine curves and the parameter checks of the hall')
            ->addArgument('krampustek', InputArgument::REQUIRED, 'Folder with the fine curves of Krampustek')
            ->addOption('measurements', null, InputOption::VALUE_REQUIRED, 'Page with the table of the subs', 'docs/measurements.html')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Folder to write into', 'docs/speakers');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $base = $this->path((string) $input->getArgument('base'));
        $takes = $this->path((string) $input->getArgument('takes'));
        $krampustek = $this->path((string) $input->getArgument('krampustek'));
        $checks = HallParamChecks::find([$takes]);
        if (null === $checks) {
            $output->writeln("No param-checks-*.json in $takes.");

            return Command::FAILURE;
        }
        $curves = [];
        foreach ([$takes, $krampustek] as $folder) {
            $found = HallHires::find([$folder]);
            if (null === $found) {
                $output->writeln("No hires-*.json in $folder.");

                return Command::FAILURE;
            }
            $curves[] = $found;
        }
        $graphs = SpeakerGraphs::draw(
            (string) file_get_contents($this->path((string) $input->getOption('measurements'))),
            new HallTakes([$takes]),
            $curves[0],
            $curves[1],
            $checks,
            StackCharts::load($base.'.bin', $base.'.dcx.json'),
        );
        $out = $this->path((string) $input->getOption('out'));
        foreach ($graphs as $name => $svg) {
            if (false === @file_put_contents("$out/$name.svg", $svg)) {
                $output->writeln("Cannot write $out/$name.svg.");

                return Command::FAILURE;
            }
        }
        $output->writeln(\sprintf('Wrote %d graphs into %s.', \count($graphs), $out));

        return Command::SUCCESS;
    }

    private function path(string $path): string
    {
        return str_starts_with($path, '/') ? $path : $this->projectDir.'/'.$path;
    }
}
