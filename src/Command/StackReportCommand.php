<?php

declare(strict_types=1);

namespace App\Command;

use App\Stack\StackCharts;
use App\Stack\StackGroups;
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
 * Writes the Settings page: the settings of every speaker group, what a second preset pair changes against them, the
 * electrical response of the labelled speaker paths, and the parameter certainty table of a <dump>.review.json beside
 * the dump when there is one (StackReview).
 */
#[AsCommand('sdwa5-dsp:stack-report', 'Write the settings and filters of every output of a preset pair as an HTML page')]
final class StackReportCommand extends Command
{
    /** The preset pair the next event starts from, and what it is */
    private const START = ['pair' => '2026-12-18-hall-tuned', 'text' => 'the state after the hall wizard of 18 December 2026'];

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
            ->addOption('changes', null, InputOption::VALUE_REQUIRED, 'Second preset pair without extension; adds what it sets differently')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'HTML file to write', 'docs/stack.html');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dump = $this->path((string) $input->getArgument('dump'));
        $dcx = $input->getArgument('dcx');
        $dcxFile = \is_string($dcx) ? $this->path($dcx) : null;
        $changes = $input->getOption('changes');
        $changesBase = \is_string($changes) ? $this->path($changes) : null;
        $changesFiles = null === $changesBase ? [] : [$changesBase.'.bin', $changesBase.'.dcx.json'];
        foreach (array_filter([$dump, $dcxFile, ...$changesFiles]) as $file) {
            if (!is_file($file) || !is_readable($file)) {
                $output->writeln('Cannot read '.$file.'.');

                return Command::FAILURE;
            }
        }

        $feed = (string) $input->getOption('feed');
        $feeds = $this->pairs('' === $feed ? [] : explode(',', $feed));
        $labels = $this->pairs(array_map('strval', array_values((array) $input->getOption('label'))));
        $stack = StackCharts::load($dump, $dcxFile, $feeds, $labels);

        $html = $this->twig->render('report/stack.html.twig', [
            'title' => 'Settings',
            'start' => self::START,
            'pair' => basename($dump, '.bin'),
            'dump' => basename($dump),
            'dcx' => null === $dcxFile ? null : basename($dcxFile),
            'settings' => StackGroups::SETTINGS,
            'groups' => StackGroups::rows($stack),
            'changed' => null === $changesBase ? null : basename($changesBase),
            'changes' => [] === $changesFiles ? null : StackGroups::changes($stack, StackCharts::load($changesFiles[0], $changesFiles[1], $feeds, $labels)),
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
