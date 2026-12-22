<?php

namespace App\Controller;

use App\Bridge\BridgeClient;
use App\Event\EventStore;
use App\Measurement\Agreement;
use App\Measurement\MeasurePlan;
use App\Measurement\Measurer;
use App\Measurement\MeasureSet;
use App\Measurement\MicCheck;
use App\Measurement\MicMatch;
use App\Measurement\MicMatchSet;
use App\Measurement\Playback;
use App\Measurement\RecorderFactory;
use App\Tuning\TakeContext;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The mics of the open event: which one is on which input, and the calibration files that bring them onto one mic. The
 * matching takes themselves are a take set (TakesController). Errors as in Api::call().
 */
#[Route('/api/event/mics', format: 'json')]
#[AsController]
final readonly class MicsController
{
    private const MAX_SECONDS = 60;

    public function __construct(
        private EventStore $events,
        private Measurer $measurer,
        private BridgeClient $bridge,
        private RecorderFactory $recorders,
        #[Autowire('%sdwa5_dsp.calibration_dir%')]
        private string $calibrations,
        #[Autowire('%kernel.project_dir%')]
        private string $project,
    ) {
    }

    /**
     * {"files": the calibration files of the open event's first takes, the ones to use}.
     */
    #[Route('', methods: ['GET'])]
    public function index(): JsonResponse
    {
        return Api::call(function (): array {
            $event = $this->events->current();

            return ['files' => null === $event ? [] : array_map(basename(...), glob(\sprintf('%s/%s-*-r1-in*.txt', $this->calibrations, $event)) ?: [])];
        });
    }

    /**
     * {"mics": [1, 2, 3], "reference_input": 6, "device", "seconds": 30, "time"}: records without a signal while the mics
     * are tapped in this order, and answers MicCheck::of() with "take", the name of the recording.
     */
    #[Route('/check', methods: ['POST'])]
    public function check(Request $request): JsonResponse
    {
        return Api::call(function () use ($request): array {
            $directory = $this->events->directory();
            $body = Api::body($request);
            $device = Api::text($body, 'device');
            $plan = new MeasurePlan(null, 0.0, null, 'none', Api::integer($body, 'seconds', 30), 0.0, 0.0, '' === $device ? $this->recorders->defaultDevice() : $device, Api::mics($body), Api::integer($body, 'reference_input', 6));
            if ($plan->seconds > self::MAX_SECONDS) {
                throw new \InvalidArgumentException(\sprintf('A mic check records %d s at most.', self::MAX_SECONDS));
            }
            set_time_limit(60 + 4 * $plan->seconds);
            $playback = new Playback($this->bridge);
            [$name, $check] = $playback->exclusive(function () use ($playback, $directory, $plan): array {
                $name = 'mic-check-'.self::next($directory);
                $base = $directory.'/'.$name;
                $before = TakeContext::snapshot();
                $meta = $this->measurer->take($playback, $this->bridge, $plan, $base.'.wav');
                TakeContext::merge($base.'.json', ['before' => $before, 'after' => TakeContext::snapshot(), 'mixer' => TakeContext::mixer(), 'event' => $this->events->current(), 'spots' => $this->events->spots()]);
                $check = MicCheck::of($base.'.wav', $plan->mics(), $plan->referenceInput);
                $json = json_encode($check + $meta, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";
                if (\strlen($json) !== @file_put_contents($base.'.check.json', $json)) {
                    throw new \RuntimeException(\sprintf('Cannot write %s.check.json.', $base));
                }

                return [$name, $check];
            });

            return ['take' => $name] + $check + $this->logged($body, 'Mic check', $name.': '.MicCheck::text($check));
        });
    }

    /**
     * {"set": "match", "relative": 1, "time"}: compares the curves of a take set in which the mics stood side by side.
     * Answers {"accepted", "mics": MicMatchSet::agreement() by input, "files": by input, the ones to use}. Without
     * agreement nothing is written and "files" is empty.
     */
    #[Route('/match', methods: ['POST'])]
    public function match(Request $request): JsonResponse
    {
        return Api::call(function () use ($request): array {
            $directory = $this->events->directory();
            $body = Api::body($request);
            $name = Api::text($body, 'set', 'match');
            $relative = Api::integer($body, 'relative', 1);
            $takes = self::takes($directory, $name);
            $mics = MicMatchSet::agreement(array_values($takes), $relative);
            $accepted = !\in_array(false, array_column($mics, 'accepted'), true);
            $files = [];
            if ($accepted) {
                $event = $this->events->current();
                $curves = [];
                foreach ($takes as $take => $data) {
                    $curves[$event.'-'.$take] = ['source' => \sprintf('files/measurements/%s/%s.json', $event, $take), 'curves' => MicMatch::curves($data, $relative)];
                }
                $saved = MicMatchSet::save($curves, $relative, Path::makeRelative($this->calibrations, $this->project), $this->project.'/');
                $files = array_map(basename(...), $saved[array_key_first($saved)] ?? []);
            }
            $text = [];
            foreach ($mics as $mic => $row) {
                $text[] = \sprintf('IN%d %s', $mic, $row['problem'] ?? \sprintf('%.2f dB at %s', $row['spread'], Agreement::band($row['band'])));
            }
            $line = \sprintf('%s onto IN%d %s: %s', $name, $relative, $accepted ? 'accepted' : 'not accepted', implode(', ', $text));

            return ['accepted' => $accepted, 'mics' => (object) $mics, 'files' => (object) $files] + $this->logged($body, 'Mic matching', $line.([] === $files ? '' : '; use '.implode(', ', $files)));
        });
    }

    /**
     * The takes of a complete set that nothing corrected.
     *
     * @return array<string, array<mixed>> by name
     */
    private static function takes(string $directory, string $name): array
    {
        $sets = array_column(MeasureSet::all($directory), null, 'set');
        $set = $sets[$name] ?? throw new \InvalidArgumentException(\sprintf('There is no set "%s".', $name));
        if (isset($set['error']) || 'bad' === $set['flag'] || !\is_array($set['takes']) || \count($set['takes']) < MeasureSet::REPEATS) {
            throw new \InvalidArgumentException(\sprintf('The set "%s" is flagged bad or has fewer than %d takes.', $name, MeasureSet::REPEATS));
        }
        $takes = [];
        foreach ($set['takes'] as $take) {
            $data = json_decode((string) @file_get_contents($directory.'/'.$take.'.json'), true);
            if (!\is_array($data) || !\is_array($data['channels'] ?? null)) {
                throw new \RuntimeException(\sprintf('Cannot read %s.json.', $take));
            }
            if ([] !== array_filter(array_column($data['channels'], 'calibration'))) {
                throw new \InvalidArgumentException(\sprintf('The set "%s" was taken with a calibration file. Match from one without.', $name));
            }
            $takes[$take] = $data;
        }

        return $takes;
    }

    private static function next(string $directory): int
    {
        $numbers = [0];
        foreach (scandir($directory) ?: [] as $file) {
            if (preg_match('/^mic-check-(\d+)\./', $file, $match)) {
                $numbers[] = (int) $match[1];
            }
        }

        return max($numbers) + 1;
    }

    /**
     * @param array<mixed> $body
     *
     * @return array{log_error?: string}
     */
    private function logged(array $body, string $step, string $line): array
    {
        $error = $this->events->note($body['time'] ?? null, $step, $line);

        return null === $error ? [] : ['log_error' => $error];
    }
}
