<?php

namespace App\Command;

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
 * Writes the session report page (see SessionReport) for one or more fixture directories as standalone HTML,
 * which links docs.css next to it.
 */
#[AsCommand('sdwa5-dsp:session-report', 'Write the plots of home tuning sessions as an HTML page')]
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
            ->addArgument('dirs', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'Fixture directories with take JSON')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'HTML file to write', 'docs/home-sessions.html');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dirs = array_values(array_map($this->path(...), (array) $input->getArgument('dirs')));
        $out = $this->path((string) $input->getOption('out'));
        $report = new SessionReport($dirs);

        $html = $this->twig->render('report/sessions.html.twig', [
            'sections' => $report->sections(),
            'setup' => $report->setup(),
            'dirs' => (array) $input->getArgument('dirs'),
        ]);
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
