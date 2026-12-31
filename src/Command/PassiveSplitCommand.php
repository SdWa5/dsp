<?php

declare(strict_types=1);

namespace App\Command;

use App\Docs\PassiveSplit;
use App\Docs\SpeakerGraphs;
use App\Tuning\Report\Hall\HallParamChecks;
use App\Tuning\Report\Hall\HallTakes;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Searches the passive crossover of our own top, see PassiveSplit: which frequency and which L-pad would bring it
 * closest to the two factory tops of the hall, or to a flat line at the microphones, and what the design reaches.
 */
#[AsCommand('sdwa5-dsp:passive-split', 'Search the crossover frequency and the L-pad of our own top')]
final class PassiveSplitCommand extends Command
{
    private const LOUDER = [-5, 0, 5];

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('takes', InputArgument::REQUIRED, 'Folder with the takes and the parameter checks of the hall');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $takes = (string) $input->getArgument('takes');
        $takes = str_starts_with($takes, '/') ? $takes : $this->projectDir.'/'.$takes;
        $checks = HallParamChecks::find([$takes]);
        if (null === $checks) {
            $output->writeln("No param-checks-*.json in $takes.");

            return Command::FAILURE;
        }
        $tops = SpeakerGraphs::treble(new HallTakes([$takes]), $checks);
        $targets = ['originals' => $tops['originals'], 'flat' => array_fill_keys(array_keys($tops['originals']), 0.0)];

        $table = new Table($output);
        $table->setHeaders(['Target', 'HF horns', 'HF to MF', 'Earlier board', 'Design', 'its gain', 'Best', 'at', 'HF pad', 'MF pad', 'its gain']);
        foreach ($targets as $target => $levels) {
            foreach (['without' => $tops['bare'], 'with' => $tops['horns']] as $horns => $measured) {
                foreach (self::LOUDER as $louder) {
                    $former = PassiveSplit::rate($measured, $levels, $louder, pad: PassiveSplit::FORMER_PAD);
                    $design = PassiveSplit::rate($measured, $levels, $louder);
                    $best = PassiveSplit::best($measured, $levels, $louder);
                    $table->addRow([
                        $target,
                        $horns,
                        \sprintf('%+d dB', $louder),
                        \sprintf('%.2f dB', $former['deviation']),
                        \sprintf('%.2f dB', $design['deviation']),
                        \sprintf('%+.1f dB', $design['gain']),
                        \sprintf('%.2f dB', $best['deviation']),
                        \sprintf('%.2f kHz', $best['split'] / 1000),
                        \sprintf('%.1f dB', max($best['pad'], 0)),
                        \sprintf('%.1f dB', max(-$best['pad'], 0)),
                        \sprintf('%+.1f dB', $best['gain']),
                    ]);
                }
            }
        }
        $table->render();
        $output->writeln(\sprintf('The two originals differ by %.2f dB from each other.', PassiveSplit::rate($tops['first'], $tops['second'], 0, pad: PassiveSplit::FORMER_PAD)['deviation']));

        return Command::SUCCESS;
    }
}
