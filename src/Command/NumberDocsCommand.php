<?php

declare(strict_types=1);

namespace App\Command;

use App\Docs\Numbering;
use App\Docs\PageHead;
use App\Docs\PageMenu;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Numbers the sections and figures of the docs pages in place (Numbering), writes their titles and descriptions for
 * search engines (PageHead) and the menu beside them (PageMenu). It runs after every edit by hand and after every page
 * generator, which write their pages without all three; the tests of the three fail when it was forgotten.
 */
#[AsCommand('sdwa5-dsp:number-docs', 'Number the sections and figures of the docs pages and write their titles and menu')]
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
            $numbered = self::finish($html, basename($page));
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

    /**
     * The page with its numbers, its head and its menu.
     *
     * @param string $page file name, such as "wiring.html"
     */
    public static function finish(string $html, string $page): string
    {
        return PageMenu::apply(PageHead::apply(Numbering::number($html), $page), $page);
    }

    private function path(string $path): string
    {
        return str_starts_with($path, '/') ? $path : $this->projectDir.'/'.$path;
    }
}
