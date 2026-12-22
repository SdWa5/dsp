<?php

declare(strict_types=1);

namespace App\Command;

use App\Stack\StackCharts;
use App\Stack\StackReview;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/**
 * Writes the electrical response of the labelled speaker paths as a standalone report, with the parameter certainty
 * table of a <dump>.review.json beside the dump when there is one (StackReview).
 */
#[AsCommand('sdwa5-dsp:stack-report', 'Draw the filters of every output of a preset pair as an HTML page')]
final class StackReportCommand extends Command
{
    /** Use the report templates and resolve relative paths from the project directory. */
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
            ->addArgument('dump', InputArgument::REQUIRED, 'Saved 8x8 binary dump')
            ->addArgument('dcx', InputArgument::OPTIONAL, 'Saved DCX state JSON')
            ->addOption('feed', null, InputOption::VALUE_REQUIRED, 'Comma-separated outN:input feeds (empty for direct outputs)', implode(',', self::entries(StackCharts::FEED)))
            ->addOption('label', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Output label as outN:text, in drawing order', self::entries(StackCharts::LABELS))
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'HTML file to write', 'docs/stack.html');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dump = $this->path((string) $input->getArgument('dump'));
        $dcx = $input->getArgument('dcx');
        $dcxFile = \is_string($dcx) ? $this->path($dcx) : null;
        foreach (array_filter([$dump, $dcxFile]) as $file) {
            if (!is_file($file) || !is_readable($file)) {
                $output->writeln('Cannot read '.$file.'.');

                return Command::FAILURE;
            }
        }

        $feed = (string) $input->getOption('feed');
        $stack = StackCharts::load(
            $dump,
            $dcxFile,
            $this->pairs('' === $feed ? [] : explode(',', $feed)),
            $this->pairs(array_map('strval', array_values((array) $input->getOption('label')))),
        );

        $html = $this->twig->render('report/stack.html.twig', [
            'title' => 'Stack',
            'dump' => basename($dump),
            'dcx' => null === $dcxFile ? null : basename($dcxFile),
            'paths' => $stack->paths(),
            'muted' => $stack->muted(),
            'warnings' => $stack->warnings(),
            'review' => StackReview::find($dump),
            ...StackCharts::charts($stack),
        ]);
        $out = $this->path((string) $input->getOption('out'));
        $html = preg_replace('/^[ \t]+$/m', '', $html) ?? $html;
        if (false === @file_put_contents($out, $html)) {
            $output->writeln('Cannot write '.$out.'.');

            return Command::FAILURE;
        }
        $output->writeln('Wrote '.$out.'.');

        return Command::SUCCESS;
    }

    /**
     * @param array<string, string> $pairs
     *
     * @return list<string> outN:value
     */
    private static function entries(array $pairs): array
    {
        return array_map(static fn (string $out, string $value): string => $out.':'.$value, array_keys($pairs), array_values($pairs));
    }

    /**
     * @param list<string> $entries
     *
     * @return array<string, string>
     */
    private function pairs(array $entries): array
    {
        $pairs = [];
        foreach ($entries as $entry) {
            $parts = explode(':', $entry, 2);
            if (2 !== \count($parts) || '' === $parts[0] || '' === $parts[1]) {
                throw new \InvalidArgumentException('Invalid output entry '.$entry);
            }
            $pairs[$parts[0]] = $parts[1];
        }

        return $pairs;
    }

    private function path(string $path): string
    {
        return str_starts_with($path, '/') ? $path : $this->projectDir.'/'.$path;
    }
}
