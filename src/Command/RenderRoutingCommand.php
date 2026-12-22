<?php

namespace App\Command;

use App\Routing\Collapse;
use App\Routing\DotWriter;
use App\Routing\RigLoader;
use App\Routing\SvgPostProcessor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Draws the routing diagrams of docs/routing/<rig>.yaml: for every view of Collapse::views() a <rig>-<view>.dot
 * and, through Graphviz dot, a <rig>-<view>.svg next to the model. Files of views that no longer exist are
 * deleted. docs/routing.md shows the SVGs; run tools/render-docs.sh afterwards.
 */
#[AsCommand('sdwa5-dsp:render-routing', 'Draw the routing diagrams of docs/routing/*.yaml with Graphviz')]
final class RenderRoutingCommand extends Command
{
    public const DIR = 'docs/routing';

    public function __construct(
        private readonly RigLoader $loader,
        private readonly DotWriter $writer,
        private readonly SvgPostProcessor $svg,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('rigs', InputArgument::IS_ARRAY, 'Rig models, a path or a name in docs/routing (default: all)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dot = (new ExecutableFinder())->find('dot');
        if (null === $dot) {
            $output->writeln('<error>Graphviz dot is missing; it is installed in ddev.</error>');

            return Command::FAILURE;
        }

        $sources = (array) $input->getArgument('rigs');
        if ([] === $sources) {
            $sources = glob($this->projectDir.'/'.self::DIR.'/*.yaml') ?: [];
        }

        foreach ($sources as $source) {
            $path = $this->path((string) $source);
            if (!is_file($path)) {
                $output->writeln(\sprintf('<error>No such rig: %s</error>', $source));

                return Command::FAILURE;
            }
            $base = \dirname($path).'/'.basename($path, '.yaml');
            $written = [];
            $model = $this->loader->load($path);
            foreach (Collapse::views($model) as $view => $rig) {
                $text = $this->writer->write($rig, $model->padsLabels($view));
                $process = new Process([$dot, '-Tsvg'], null, null, $text, 30);
                $process->mustRun();
                $this->put("$base-$view.dot", $text, $output);
                $this->put("$base-$view.svg", $this->svg->finish($process->getOutput(), $text), $output);
                array_push($written, "$base-$view.dot", "$base-$view.svg");
            }
            foreach ([...glob("$base-*.dot") ?: [], ...glob("$base-*.svg") ?: []] as $stale) {
                if (!\in_array($stale, $written, true)) {
                    unlink($stale);
                    $output->writeln(\sprintf('Deleted %s.', $stale));
                }
            }
        }

        return Command::SUCCESS;
    }

    private function put(string $file, string $content, OutputInterface $output): void
    {
        if (false === file_put_contents($file, $content)) {
            throw new \RuntimeException(\sprintf('Cannot write %s.', $file));
        }
        $output->writeln(\sprintf('Wrote %s.', $file));
    }

    private function path(string $source): string
    {
        if (str_contains($source, '/') || str_ends_with($source, '.yaml')) {
            return str_starts_with($source, '/') ? $source : $this->projectDir.'/'.$source;
        }

        return $this->projectDir.'/'.self::DIR.'/'.$source.'.yaml';
    }
}
