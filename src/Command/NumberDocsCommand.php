<?php

declare(strict_types=1);

namespace App\Command;

use App\Docs\Numbering;
use App\Docs\PageHead;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Numbers the sections and figures of the docs pages in place (Numbering) and writes their titles and descriptions
 * for search engines (PageHead). It runs after every edit by hand and after every page generator, which write their
 * pages without both; NumberingTest and PageHeadTest fail when it was forgotten.
 */
#[AsCommand('sdwa5-dsp:number-docs', 'Number the sections and figures of the docs pages and write their titles')]
final class NumberDocsCommand extends Command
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
            ->addArgument('pages', InputArgument::IS_ARRAY, 'HTML pages (default: every docs/*.html)')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Write nothing, name the stale pages and exit 1 when there are any');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pages = array_map($this->path(...), (array) $input->getArgument('pages')) ?: glob($this->projectDir.'/docs/*.html') ?: [];
        $check = (bool) $input->getOption('check');
        $stale = 0;
        foreach ($pages as $page) {
            if (!is_file($page)) {
                $output->writeln(\sprintf('<error>No such page: %s</error>', $page));

                return Command::FAILURE;
            }
            $html = (string) file_get_contents($page);
            $numbered = PageHead::apply(Numbering::number($html), basename($page));
            if ($numbered === $html) {
                continue;
            }
            ++$stale;
            if (!$check && false === file_put_contents($page, $numbered)) {
                throw new \RuntimeException(\sprintf('Cannot write %s.', $page));
            }
            $output->writeln(($check ? 'stale ' : 'numbered ').basename($page));
        }

        return $check && 0 < $stale ? Command::FAILURE : Command::SUCCESS;
    }

    private function path(string $path): string
    {
        return str_starts_with($path, '/') ? $path : $this->projectDir.'/'.$path;
    }
}
