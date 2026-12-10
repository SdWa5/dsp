<?php

namespace App\Command;

use App\Measurement\Analyzer;
use App\Measurement\Jit;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The frame worker of the realtime analyzer, started by Analyzer::start() under nice. It ends with the capture.
 */
#[AsCommand('sdwa5-dsp:analyzer-worker', 'Computes the realtime analyzer frames while its capture runs (started by the editor)')]
final class AnalyzerWorkerCommand extends Command
{
    public function __construct(private readonly Analyzer $analyzer)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Before AnalyzerFrame and Fft load, so the JIT compiles their loops
        Jit::enable();
        $this->analyzer->run();

        return Command::SUCCESS;
    }
}
