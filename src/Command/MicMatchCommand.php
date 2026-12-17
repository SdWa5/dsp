<?php

namespace App\Command;

use App\Measurement\MicMatch;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Writes one calibration file per further mic of a matching take of sdwa5-dsp:measure (see MicMatch), named
 * <take>-in<input>.txt in --dir, and prints the files, the bands left out, the largest correction per mic and
 * the --cal options for later takes. Exits 1 when a mic gets no file.
 */
#[AsCommand('sdwa5-dsp:mic-match', 'Write calibration files that bring further mics onto one mic, from a take with the capsules side by side')]
final class MicMatchCommand extends Command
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
            ->addArgument('take', InputArgument::REQUIRED, 'Take JSON of sdwa5-dsp:measure, e.g. var/measure/match.json')
            ->addOption('relative', null, InputOption::VALUE_REQUIRED, 'Input of the mic the others are brought onto. Default: the take\'s --relative, else 1')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Directory for the calibration files', 'files/calibration');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = (string) $input->getArgument('take');
        try {
            $take = $this->take($file);
            $relative = $input->getOption('relative');
            if (\is_string($relative) && !preg_match('/^[1-9]\d*$/', $relative)) {
                throw new \InvalidArgumentException(\sprintf('--relative must be an input number, not "%s".', $relative));
            }
            $reference = \is_string($relative) ? (int) $relative : (\is_int($take['relative'] ?? null) ? $take['relative'] : 1);
            $curves = MicMatch::curves($take, $reference);
            if ([] === $curves) {
                throw new \InvalidArgumentException(\sprintf('The take holds no mic besides input %d.', $reference));
            }
        } catch (\InvalidArgumentException|\JsonException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        $dir = rtrim((string) $input->getOption('dir'), '/');
        (new Filesystem())->mkdir($this->path($dir));
        $name = basename($file, '.json');
        $rows = $options = $problems = [];
        foreach ($curves as $mic => $curve) {
            if (null !== $curve['problem']) {
                $problems[] = $curve['problem'];
                $rows[] = [$mic, 'none', '–', '–', '–'];
                continue;
            }
            $path = \sprintf('%s/%s-in%d.txt', $dir, $name, $mic);
            $content = MicMatch::file($curve['points'], [
                \sprintf('sdwa5-dsp:mic-match: input %d onto input %d, from %s', $mic, $reference, $file),
                \sprintf('Use with sdwa5-dsp:measure --cal=%d:%s', $mic, $path),
            ]);
            if (false === file_put_contents($this->path($path), $content)) {
                throw new \RuntimeException(\sprintf('Cannot write %s.', $path));
            }
            $largest = array_reduce($curve['points'], static fn (?array $max, array $point): array => null === $max || abs($point['db']) > abs($max['db']) ? $point : $max);
            $rows[] = [
                $mic,
                $path,
                \count($curve['points']),
                [] === $curve['left_out'] ? 'none' : implode(', ', $curve['left_out']),
                null === $largest ? '–' : \sprintf('%+.2f dB at %s', $largest['db'], $largest['label']),
            ];
            $options[] = \sprintf('--cal=%d:%s', $mic, $path);
        }

        $io->writeln(\sprintf('Mics brought onto input %d:', $reference));
        $io->table(['Input', 'File', 'Bands', 'Left out', 'Largest correction'], $rows);
        if ([] !== $options) {
            $io->writeln('For later takes: '.implode(' ', $options));
        }
        if ([] !== $problems) {
            $io->warning($problems);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * @return array<mixed>
     */
    private function take(string $file): array
    {
        $text = @file_get_contents($this->path($file));
        if (false === $text) {
            throw new \InvalidArgumentException(\sprintf('Cannot read the take "%s".', $file));
        }
        $take = json_decode($text, true, 32, \JSON_THROW_ON_ERROR);
        if (!\is_array($take)) {
            throw new \InvalidArgumentException(\sprintf('The take "%s" is no JSON object.', $file));
        }

        return $take;
    }

    private function path(string $path): string
    {
        return str_starts_with($path, '/') ? $path : $this->projectDir.'/'.$path;
    }
}
