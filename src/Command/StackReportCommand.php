<?php

declare(strict_types=1);

namespace App\Command;

use App\Model\Device;
use App\Stack\Stack;
use App\Tuning\Report\Hall\HallCharts;
use App\Tuning\Report\Sections;
use App\Tuning\SessionCharts;
use App\Tuning\SessionReport;
use Maantje\Charts\Line\Line;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/** Writes the electrical response of the labelled speaker paths as a standalone report. */
#[AsCommand('sdwa5-dsp:stack-report', 'Draw the filters of every output of a preset pair as an HTML page')]
final class StackReportCommand extends Command
{
    /** Number of logarithmically spaced steps across the displayed frequency range. */
    private const STEPS = 300;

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
            ->addOption('feed', null, InputOption::VALUE_REQUIRED, 'Comma-separated outN:input feeds (empty for direct outputs)', 'out5:A,out6:B')
            ->addOption('label', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Output label as outN:text, in drawing order', [
                'out3:SKRAM', 'out4:Flexy', 'out5:Top L', 'out6:Top R',
            ])
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'HTML file to write', 'docs/stack.html');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dump = $this->path((string) $input->getArgument('dump'));
        $dcx = $input->getArgument('dcx');
        $dcxFile = \is_string($dcx) ? $this->path($dcx) : null;
        $bytes = is_file($dump) ? @file_get_contents($dump) : false;
        if (false === $bytes) {
            $output->writeln('Cannot read '.$dump.'.');

            return Command::FAILURE;
        }
        $values = null;
        if (null !== $dcxFile) {
            $json = is_file($dcxFile) ? @file_get_contents($dcxFile) : false;
            if (false === $json) {
                $output->writeln('Cannot read '.$dcxFile.'.');

                return Command::FAILURE;
            }
            $values = json_decode($json, true, flags: \JSON_THROW_ON_ERROR)['values'] ?? null;
            if (!\is_array($values)) {
                throw new \InvalidArgumentException('Missing DCX values in '.$dcxFile.'.');
            }
        }

        $feed = (string) $input->getOption('feed');
        $stack = Stack::build(
            Device::fromDump($bytes)->toArray(),
            $values,
            $this->pairs('' === $feed ? [] : explode(',', $feed)),
            $this->pairs(array_map('strval', array_values((array) $input->getOption('label')))),
        );

        $html = $this->twig->render('report/stack.html.twig', [
            'title' => 'Stack filters: '.basename($dump).(null === $dcxFile ? '' : ' + '.basename($dcxFile)),
            'paths' => $stack->paths(),
            'muted' => $stack->muted(),
            'warnings' => $stack->warnings(),
            ...$this->charts($stack),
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

    /** @return array{legend: list<array<string, string>>, magnitude: string, phase: string} */
    private function charts(Stack $stack): array
    {
        $legend = $magnitude = $phase = [];
        $from = log10(SessionReport::PLOT_FROM_HZ);
        $to = log10(SessionReport::PLOT_TO_HZ);
        foreach ($stack->paths() as $index => $path) {
            $color = HallCharts::color($index);
            $legend[] = Sections::key($color, $path->label);
            $db = $degrees = [];
            for ($step = 0; $step <= self::STEPS; ++$step) {
                $logHz = $from + ($to - $from) * $step / self::STEPS;
                $hz = 10 ** $logHz;
                $db[] = [$logHz, $path->db($hz)];
                $degrees[] = [$logHz, $path->degrees($hz)];
            }

            $magnitude[] = new Line($db, size: SessionCharts::THICK, color: $color);
            $phase[] = new Line($degrees, size: SessionCharts::THICK, color: $color);
        }

        return [
            'legend' => $legend,
            'magnitude' => SessionCharts::stack(SessionCharts::frequencyPlot($magnitude, 'dB')),
            'phase' => SessionCharts::stack(SessionCharts::frequencyPlot($phase, '°', min: -180, max: 180)),
        ];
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
