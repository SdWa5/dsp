<?php

namespace App\Command;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Countdown\CountdownFactory;
use App\Countdown\CountdownOptions;
use App\Countdown\CountdownPlayer;
use App\Measurement\Calibration;
use App\Measurement\Fade;
use App\Measurement\Interrupt;
use App\Measurement\Jit;
use App\Measurement\Levels;
use App\Measurement\MeasurePlan;
use App\Measurement\Measurer;
use App\Measurement\MeasureSet;
use App\Measurement\Playback;
use App\Measurement\RecorderFactory;
use App\Measurement\Response;
use App\Measurement\Solo;
use App\Measurement\TestTone;
use App\Measurement\Transfer;
use App\Protocol\Channel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Plays the device's test tone on some outputs through a running bridge, records inputs of the interface and
 * prints their levels and third-octave bands.
 *
 * The outputs given play alone (see Solo), and the reference output keeps playing for the loopback. Every
 * recording puts mutes, gains and the tone back afterwards, also when it fails (see Playback). The recording
 * and a JSON file with the results stay in --dir. --wav analyses an existing recording without the bridge.
 * --reference names the input that records the reference loopback, and every other channel then also gets its
 * transfer function against it (see TransferFunction): delay, polarity, coherence and bands with phase.
 * --repeats takes a set under one name and tells whether its takes agree (see MeasureSet).
 * --restore replays what a crashed measurement left in its restore file. Ctrl+C stops before the recording and
 * puts the device back. A recording counts down before it and chimes after it as the editor's countdown settings
 * say, which the countdown options override (see CountdownPlayer).
 */
#[AsCommand('sdwa5-dsp:measure|trackdsp:measure', 'Play the test tone on outputs, record the interface and print levels and third-octave bands (needs a running bridge)')]
final class MeasureCommand extends Command implements SignalableCommandInterface
{
    /** A way coherent over fewer octaves gets a note that its delay and polarity come from a band-limited peak */
    private const BROADBAND_OCTAVES = 3;

    private ?Interrupt $interrupt = null;

    public function __construct(
        #[Autowire('%sdwa5_dsp.bridge_socket%')]
        private readonly string $defaultSocket,
        #[Autowire('%sdwa5_dsp.measure_dir%')]
        private readonly string $defaultDirectory,
        private readonly RecorderFactory $recorders,
        private readonly Measurer $measurer,
        private readonly MeasureSet $sets,
        private readonly ?CountdownFactory $countdowns = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('outputs', InputArgument::OPTIONAL, 'Comma-separated outputs to play alone, e.g. out3 or out1,out2. Without it every output plays as set')
            ->addOption('channels', 'c', InputOption::VALUE_REQUIRED, 'Comma-separated inputs of the interface to record and analyse (1-based)', '1')
            ->addOption('device', 'd', InputOption::VALUE_REQUIRED, 'ALSA capture device, e.g. plughw:CARD=UMC1820,DEV=0', $this->recorders->defaultDevice())
            ->addOption('signal', null, InputOption::VALUE_REQUIRED, 'pink, white, sine:<Hz> or none (the analog inputs play)', 'pink')
            ->addOption('trim', null, InputOption::VALUE_REQUIRED, 'dB added to the gain of every played output except the reference', '0')
            ->addOption('allow-boost', null, InputOption::VALUE_NONE, 'Allow a positive --trim')
            ->addOption('reference-output', null, InputOption::VALUE_REQUIRED, 'Output that keeps playing untrimmed for the loopback, or none', 'out8')
            ->addOption('seconds', null, InputOption::VALUE_REQUIRED, 'Recording length in whole seconds', '10')
            ->addOption('settle', null, InputOption::VALUE_REQUIRED, 'Seconds of tone before the recording', '2')
            ->addOption('fade', null, InputOption::VALUE_REQUIRED, 'Seconds over which the played outputs, not the reference, fade in after the tone starts and out before it stops; 0 for none', (string) Fade::SECONDS)
            ->addOption('cal', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Mic calibration file for the first channel, or <channel>:<file> (repeatable, corrects the bands only)')
            ->addOption('relative', null, InputOption::VALUE_REQUIRED, 'Show the other channels relative to this one')
            ->addOption('reference', null, InputOption::VALUE_REQUIRED, 'Input that records the reference loopback, for the transfer function of every other channel')
            ->addOption('wav', null, InputOption::VALUE_REQUIRED, 'Analyse this recording instead of measuring, without the bridge')
            ->addOption('save', null, InputOption::VALUE_REQUIRED, 'Base name of the recording and its JSON in --dir (default: measure-<time>)')
            ->addOption('repeats', null, InputOption::VALUE_REQUIRED, 'Take a set of this many takes named <save>-r1 and so on, and compare them. Needs --save, and --reference for the comparison')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Why a set has fewer than three takes')
            ->addOption('restore', null, InputOption::VALUE_NONE, 'Replay the restore file a crashed measurement left behind, and stop')
            ->addOption('socket', 's', InputOption::VALUE_REQUIRED, 'Bridge socket (default: $SDWA5_DSP_BRIDGE_SOCKET or var/bridge.sock)')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Directory for recordings and results (default: var/measure)');
        CountdownOptions::configure($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Jit::enable();
        $io = new SymfonyStyle($input, $output);
        $this->interrupt = new Interrupt();
        if ($input->getOption('restore')) {
            return $this->restore(self::optional($input, 'socket') ?? $this->defaultSocket, $io);
        }
        try {
            $plan = $this->plan($input);
            $relative = null === ($value = self::optional($input, 'relative')) ? null : MeasurePlan::input($value, '--relative');
            if (null !== $relative && !\in_array($relative, $plan->channels, true)) {
                throw new \InvalidArgumentException(\sprintf('--relative=%d is not among the recorded channels %s.', $relative, implode(',', $plan->channels)));
            }
            $calibrations = Calibration::options((array) $input->getOption('cal'), $plan->channels);
            $wav = self::optional($input, 'wav');
            $name = self::optional($input, 'save');
            if (null !== $name) {
                $name = preg_replace('/\.(wav|json)$/i', '', $name) ?? $name;
                if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
                    throw new \InvalidArgumentException('--save takes a file name without a directory, of letters, digits, dot, dash and underscore.');
                }
            }
            $stored = null !== $wav;
            if ($stored && null !== $input->getArgument('outputs')) {
                throw new \InvalidArgumentException('--wav analyses an existing recording. Leave out the outputs.');
            }
            $repeats = null === self::optional($input, 'repeats') ? null : self::integer($input, 'repeats');
            if (null !== $repeats && ($stored || null === $name || null !== $relative)) {
                throw new \InvalidArgumentException('--repeats needs --save and goes with neither --wav nor --relative.');
            }
            $bridge = new BridgeClient(self::optional($input, 'socket') ?? $this->defaultSocket);
            $countdown = $stored || null === $this->countdowns ? null : $this->countdowns->create(
                $bridge,
                $this->countdowns->settings()->with(CountdownOptions::overrides($input)),
                $this->interrupt,
                static fn (string $line) => $io->writeln($line),
            );
        } catch (\InvalidArgumentException|\OutOfRangeException|\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        $directory = self::optional($input, 'dir') ?? $this->defaultDirectory;
        if (null !== $repeats) {
            return $this->set($bridge, $plan, $directory, $name, $repeats, self::optional($input, 'reason'), $calibrations, $countdown, $io);
        }
        try {
            $meta = [];
            if ($stored) {
                $json = null === $name ? null : self::path($directory, $name.'.json');
            } else {
                $name ??= 'measure-'.date('Ymd-His');
                $wav = self::path($directory, $name.'.wav');
                $json = self::path($directory, $name.'.json');
                try {
                    $countdown?->start($name, $plan->seconds + $plan->settle);
                    $meta = $this->measurer->take(new Playback($bridge, interrupt: $this->interrupt, quiet: Playback::QUIET), $bridge, $plan, $wav, static fn (Solo $solo, TestTone $tone) => self::announce($solo, $tone, $plan, $io));
                } finally {
                    $countdown?->end();
                }
            }
            $result = $this->measurer->analyse($wav, $plan, $calibrations);
            self::report($result['analysis'], $relative, $io);
            if (null !== $result['warning']) {
                $io->warning($result['warning']);
            } elseif (null !== $plan->referenceInput) {
                self::transfers($result['transfers'], $plan->referenceInput, $io);
            }
            if (null !== $json) {
                file_put_contents($json, json_encode(Measurer::json($wav, $meta, $result, $calibrations, $relative, $plan->referenceInput), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
                $io->writeln(\sprintf('Saved %s%s.', $stored ? '' : $wav.' and ', $json));
            }
        } catch (BridgeException|\RuntimeException|\InvalidArgumentException|\LengthException|\JsonException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return Interrupt::signals();
    }

    /**
     * Lets Playback stop before the recording and put the device back. arecord gets the signal too.
     */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->interrupt?->trigger();

        return false;
    }

    /**
     * @param array<int, array{file: string, curve: Response}> $calibrations
     */
    private function set(BridgeClient $bridge, MeasurePlan $plan, string $directory, string $name, int $repeats, ?string $reason, array $calibrations, ?CountdownPlayer $countdown, SymfonyStyle $io): int
    {
        try {
            $set = $this->sets->run($bridge, $plan, $directory, $name, $repeats, $reason, $calibrations, [], $countdown, $this->interrupt, static fn (string $line) => $io->writeln($line));
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ([] !== $set['warnings']) {
            $io->warning($set['warnings']);
        }
        $rows = [];
        foreach ($set['agreement']['inputs'] ?? [] as $input => ['spread' => $spread, 'band' => $band, 'accepted' => $accepted]) {
            $rows[] = [$input, \sprintf('%.2f dB', $spread), $band, $accepted ? 'yes' : 'no'];
        }
        if ([] !== $rows) {
            $io->table(['Input', 'Largest difference', 'Band', 'Accepted'], $rows);
        }
        $io->writeln(\sprintf('%s/%s: %s', $directory, $name, MeasureSet::verdict($set)));

        return isset($set['error']) || false === ($set['agreement']['accepted'] ?? true) ? Command::FAILURE : Command::SUCCESS;
    }

    private function restore(string $socket, SymfonyStyle $io): int
    {
        try {
            $saved = (new Playback(new BridgeClient($socket)))->recover();
        } catch (BridgeException|\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if (null === $saved) {
            $io->writeln('Nothing to restore.');
        } else {
            $riders = array_map(static fn (array $rider): string => Channel::label((int) ($rider['channel'] ?? -1)), $saved['riders']);
            $io->success(\sprintf('Put back %d frame%s from the measurement of %s%s.', \count($saved['frames']), 1 === \count($saved['frames']) ? '' : 's', $saved['time'], [] === $riders ? '' : ' and started the riders on '.implode(', ', $riders).' again'));
        }

        return Command::SUCCESS;
    }

    /**
     * The options of the take, checked before anything talks to the bridge.
     */
    private function plan(InputInterface $input): MeasurePlan
    {
        $outputs = null;
        $argument = $input->getArgument('outputs');
        if (\is_string($argument) && '' !== trim($argument)) {
            $outputs = array_values(array_unique(array_map(Channel::parse(...), explode(',', $argument))));
        }
        $reference = strtolower((string) self::optional($input, 'reference-output'));
        $reference = '' === $reference || 'none' === $reference ? null : Channel::parse($reference);
        $referenceInput = self::optional($input, 'reference');

        return new MeasurePlan(
            $outputs,
            self::number($input, 'trim'),
            $reference,
            (string) self::optional($input, 'signal'),
            self::integer($input, 'seconds'),
            self::number($input, 'settle'),
            self::number($input, 'fade'),
            (string) self::optional($input, 'device'),
            self::channels($input),
            null === $referenceInput ? null : MeasurePlan::input($referenceInput, '--reference'),
            (bool) $input->getOption('allow-boost'),
        );
    }

    /**
     * What the take is about to play.
     */
    private static function announce(Solo $solo, TestTone $tone, MeasurePlan $plan, SymfonyStyle $io): void
    {
        $played = array_map(static fn (int $ch): string => Channel::label($ch).($ch === $solo->reference ? ' (reference)' : ''), $solo->played);
        $io->writeln(\sprintf('%s on %s%s.', $tone->label(), [] === $played ? 'no output' : implode(', ', $played), $solo->solo ? ', the other outputs muted' : ''));
        if ([] !== $solo->notes) {
            $io->note($solo->notes);
        }
        if ([] !== $solo->warnings) {
            $io->warning($solo->warnings);
        }
        if ([] !== $solo->gains) {
            $io->table(['Output', 'Gain', 'Recording', 'Trim'], array_map(
                static fn (int $ch, array $g): array => [Channel::label($ch), \sprintf('%+.1f dB', $g['from']), \sprintf('%+.1f dB', $g['to']), \sprintf('%+.1f dB', $g['to'] - $g['from'])],
                array_keys($solo->gains), $solo->gains,
            ));
        }
        $io->writeln(\sprintf('Recording %d s from %s…', $plan->seconds, $plan->device));
    }

    /**
     * The transfer functions as a summary and a band table.
     *
     * @param array<int, Transfer> $transfers
     */
    private static function transfers(array $transfers, int $reference, SymfonyStyle $io): void
    {
        if ([] === $transfers) {
            return;
        }
        $io->writeln(\sprintf('Transfer function against input %d:', $reference));
        $io->table(['Input', 'Delay', 'Polarity', 'Coherent', 'γ²'], array_map(static fn (int $channel, Transfer $t): array => [
            $channel,
            null === $t->delay ? \sprintf('no clear peak (lag %d samples)', $t->lag) : \sprintf('%.2f samples, %.3f ms', $t->delay, $t->delayMs()),
            $t->polarity->value,
            null === ($range = $t->coherentRange()) ? 'nowhere' : $range['from'].' to '.$range['to'],
            \sprintf('%.2f', $range['coherence'] ?? $t->meanCoherence()),
        ], array_keys($transfers), $transfers));
        $narrow = array_keys(array_filter($transfers, static fn (Transfer $t): bool => null !== $t->delay && ($t->coherentRange()['octaves'] ?? 0.0) < self::BROADBAND_OCTAVES));
        if ([] !== $narrow) {
            $io->note(\sprintf('%s %s coherent over less than %d octaves. There the delay is the group delay of that band and the polarity only a hint, so align such a way by its phase in the crossover region.', 1 === \count($narrow) ? 'Input' : 'Inputs', implode(', ', $narrow).(1 === \count($narrow) ? ' is' : ' are'), self::BROADBAND_OCTAVES));
        }
        $rows = [];
        foreach ($transfers[array_key_first($transfers)]->bands as $i => $band) {
            $row = [$band['label']];
            foreach ($transfers as $t) {
                $b = $t->bands[$i];
                array_push($row, \sprintf('%+.1f', $b['db']), null === $b['phase'] ? '–' : \sprintf('%+.0f°', $b['phase']), \sprintf('%.2f', $b['coherence']));
            }
            $rows[] = $row;
        }
        $headers = ['Band'];
        foreach (array_keys($transfers) as $channel) {
            array_push($headers, 'In'.$channel.' dB', 'Phase', 'γ²');
        }
        $io->writeln(\sprintf('Transfer function bands, the phase without the delay and hidden below γ² %.1f:', Transfer::PHASE_COHERENCE));
        $io->table($headers, $rows);
        foreach ($transfers as $t) {
            if ([] !== $t->warnings) {
                $io->warning($t->warnings);
                break;
            }
        }
    }

    /**
     * @param array<int, array{levels: Levels, bands: list<array{hz: float, label: string, db: float}>}> $analysis
     */
    private static function report(array $analysis, ?int $relative, SymfonyStyle $io): void
    {
        $base = null === $relative ? null : $analysis[$relative];
        $io->table(
            array_merge(['Input', 'RMS', 'Peak', 'Crest', 'Clipped'], null === $relative ? [] : ['RMS vs In'.$relative]),
            array_map(static fn (int $channel, array $a): array => array_merge(
                [$channel, self::db($a['levels']->rms), self::db($a['levels']->peak), \sprintf('%.1f dB', $a['levels']->crest()), $a['levels']->clipped],
                null === $base ? [] : [self::db($a['levels']->rms, $base['levels']->rms)],
            ), array_keys($analysis), $analysis),
        );
        $columns = array_values(array_filter(array_keys($analysis), static fn (int $channel): bool => $channel !== $relative));
        if ([] !== $columns) {
            $rows = [];
            foreach ($analysis[$columns[0]]['bands'] as $i => $band) {
                $rows[] = array_merge([$band['label']], array_map(static fn (int $channel): string => self::db($analysis[$channel]['bands'][$i]['db'], $base['bands'][$i]['db'] ?? null), $columns));
            }
            $io->writeln(null === $relative ? 'Third-octave bands in dBFS:' : \sprintf('Third-octave bands relative to input %d in dB:', $relative));
            $io->table(array_merge(['Band'], array_map(static fn (int $channel): string => 'In'.$channel, $columns)), $rows);
        }
        foreach ($analysis as $channel => $a) {
            if ($a['levels']->peak <= Levels::FLOOR) {
                $io->warning(\sprintf('Input %d delivers digital silence.', $channel));
            } elseif (null !== $warning = $a['levels']->clipWarning(\sprintf('Input %d', $channel))) {
                $io->warning($warning);
            }
        }
    }

    /**
     * A level, or with $base its difference to that one. Silence reads as such.
     */
    private static function db(float $db, ?float $base = null): string
    {
        if ($db <= Levels::FLOOR || (null !== $base && $base <= Levels::FLOOR)) {
            return null === $base && $db <= Levels::FLOOR ? 'silent' : '–';
        }

        return null === $base ? \sprintf('%.1f', $db) : \sprintf('%+.1f', $db - $base);
    }

    /**
     * @return non-empty-list<int>
     */
    private static function channels(InputInterface $input): array
    {
        $channels = [];
        foreach (explode(',', (string) self::optional($input, 'channels')) as $value) {
            $channels[] = MeasurePlan::input($value, '--channels');
        }

        return array_values(array_unique($channels));
    }

    /**
     * A new file in the directory, which is created when missing. An existing file is never overwritten.
     */
    private static function path(string $directory, string $name): string
    {
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $directory));
        }
        $path = $directory.'/'.$name;
        if (file_exists($path)) {
            throw new \RuntimeException(\sprintf('%s exists already. Choose another name with --save.', $path));
        }

        return $path;
    }

    private static function optional(InputInterface $input, string $option): ?string
    {
        $value = $input->getOption($option);

        return \is_string($value) && '' !== $value ? $value : null;
    }

    private static function number(InputInterface $input, string $option): float
    {
        $value = self::optional($input, $option);
        if (null === $value || !is_numeric($value)) {
            throw new \InvalidArgumentException(\sprintf('--%s must be a number.', $option));
        }

        return (float) $value;
    }

    private static function integer(InputInterface $input, string $option): int
    {
        $value = self::optional($input, $option);
        if (null === $value || !preg_match('/^\d+$/', $value)) {
            throw new \InvalidArgumentException(\sprintf('--%s must be a whole number.', $option));
        }

        return (int) $value;
    }
}
