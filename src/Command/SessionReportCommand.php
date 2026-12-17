<?php

namespace App\Command;

use App\Tuning\HallReport;
use App\Tuning\Report\Hall\HallTakes;
use App\Tuning\SessionReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/**
 * Writes the session report page for one or more fixture directories as standalone HTML, which links docs.css next
 * to it: the home page (see SessionReport) from `tune take` JSON, the hall page (see HallReport) when the first
 * directory holds `measure` takes.
 */
#[AsCommand('sdwa5-dsp:session-report', 'Write the plots of the home tuning sessions or of the hall takes as an HTML page')]
final class SessionReportCommand extends Command
{
    public function __construct(
        private readonly Environment $twig,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('dirs', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'Fixture directories with take JSON of tune take, or of measure for the hall page')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'HTML file to write (default: docs/home-sessions.html, or docs/hall-sessions.html for measure takes)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dirs = array_values(array_map($this->path(...), (array) $input->getArgument('dirs')));
        $hall = HallTakes::holds($dirs[0]);
        $out = $this->path(\is_string($input->getOption('out')) ? $input->getOption('out') : 'docs/'.($hall ? HallReport::PAGE : 'home-sessions.html'));
        $report = $hall ? new HallReport($dirs) : new SessionReport($dirs);

        $html = $this->twig->render('report/sessions.html.twig', [
            'sections' => $report->sections(),
            'setup' => $report->setup(),
            'dirs' => (array) $input->getArgument('dirs'),
        ] + ($hall ? [
            'page' => HallReport::PAGE,
            'title' => HallReport::TITLE,
            'closing' => 'The rig, spot S and the mic spots F1 to F3 are under Hall rig; the take log in context.md of the session folder, its rows listed under each section.',
        ] : []));
        // The SVG renderer emits spaces on otherwise empty lines.
        $html = preg_replace('/^[ \t]+$/m', '', $html) ?? $html;
        if (false === file_put_contents($out, $html)) {
            throw new \RuntimeException(\sprintf('Cannot write %s.', $out));
        }
        $output->writeln(\sprintf('Wrote %s.', $out));

        return Command::SUCCESS;
    }

    private function path(string $path): string
    {
        return str_starts_with($path, '/') ? $path : $this->projectDir.'/'.$path;
    }
}
