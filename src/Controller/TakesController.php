<?php

namespace App\Controller;

use App\Bridge\BridgeClient;
use App\Countdown\CountdownFactory;
use App\Dcx\Dcx;
use App\Dcx\DcxPort;
use App\Event\EventStore;
use App\Measurement\Calibration;
use App\Measurement\Duplex;
use App\Measurement\Fade;
use App\Measurement\Interrupt;
use App\Measurement\MeasurePlan;
use App\Measurement\MeasureSet;
use App\Measurement\RecorderFactory;
use App\Protocol\Channel;
use App\Tuning\RigFactory;
use App\Tuning\Tuning;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The take sets of the open event (MeasureSet). A request that measures blocks for the whole set, with the countdown
 * before it as the countdown settings say; the overlay's Cancel ends it. Errors as in Api::call().
 */
#[Route('/api/event/takes', format: 'json')]
#[AsController]
final readonly class TakesController
{
    /** Seconds of recording in one request at most */
    private const MAX_SECONDS = 300;

    public function __construct(
        private EventStore $events,
        private MeasureSet $sets,
        private BridgeClient $bridge,
        private DcxPort $port,
        private RecorderFactory $recorders,
        private CountdownFactory $countdowns,
        private Duplex $duplex,
        #[Autowire('%sdwa5_dsp.tuning_dir%')]
        private string $tuning,
        #[Autowire('%sdwa5_dsp.calibration_dir%')]
        private string $calibrations,
    ) {
    }

    /**
     * {"sets": MeasureSet::all() of the open event, "devices", "device": the configured one, "calibrations": file names}.
     */
    #[Route('', methods: ['GET'])]
    public function index(): JsonResponse
    {
        return Api::call(fn (): array => [
            'sets' => null === $this->events->current() ? [] : MeasureSet::all($this->events->directory()),
            'devices' => $this->recorders->devices(),
            'device' => $this->recorders->defaultDevice(),
            'calibrations' => $this->files(),
        ]);
    }

    /**
     * {"set": "stack-before", "outputs": "out5,out6" or "" for every output as set, "mics": [1, 2, 3], "reference_input": 6,
     * "reference_output": "out7", "device", "seconds": 20, "trim": -20, "signal": "pink", "repeats": 3, "reason": needed
     * below three takes, "cal": {"2": file name of index()}, "amp", "note", "time": "18:05" to log it}. Answers {"set"},
     * whose "error" says why a set ended early, plus "log_error" when the log failed.
     */
    #[Route('', methods: ['POST'])]
    public function take(Request $request): JsonResponse
    {
        return Api::call(function () use ($request): array {
            $directory = $this->events->directory();
            $body = Api::body($request);
            $repeats = Api::integer($body, 'repeats', MeasureSet::REPEATS);
            $plan = $this->plan($body);
            if ($repeats * $plan->seconds > self::MAX_SECONDS) {
                throw new \InvalidArgumentException(\sprintf('A set records %d s at most.', self::MAX_SECONDS));
            }
            $calibrations = $this->calibrations($body, $plan);
            $note = Api::text($body, 'note');
            $settings = $this->countdowns->settings();
            set_time_limit((int) $settings->lead + $repeats * (60 + 4 * $plan->seconds));
            $interrupt = new Interrupt();
            $set = $this->sets->run(
                $this->bridge,
                $plan,
                $directory,
                Api::text($body, 'set'),
                $repeats,
                Api::text($body, 'reason'),
                $calibrations,
                $this->context(Api::text($body, 'amp'), $note),
                $this->countdowns->create($this->bridge, $settings, $interrupt),
                $interrupt,
            );
            $played = null === $plan->outputs ? 'every output' : implode(',', array_map(Channel::label(...), $plan->outputs));
            $line = \sprintf('%s, %s at %+g dB, %d × %d s: %s', $set['set'], $played, $plan->trim, $repeats, $plan->seconds, MeasureSet::verdict($set));

            return $this->logged($body, $set, $line.('' === $note ? '' : '; '.$note));
        });
    }

    /**
     * {"set", "flag": "bad" or null, "note", "time"}: marks a set and logs it, or takes the mark back.
     */
    #[Route('/flag', methods: ['POST'])]
    public function flag(Request $request): JsonResponse
    {
        return Api::call(function () use ($request): array {
            $body = Api::body($request);
            $flag = $body['flag'] ?? null;
            if (null !== $flag && !\is_string($flag)) {
                throw new \InvalidArgumentException('"flag" must be "bad" or null.');
            }
            $note = Api::text($body, 'note');
            $set = MeasureSet::flag($this->events->directory(), Api::text($body, 'set'), $flag, $note);

            return $this->logged($body, $set, \sprintf('%s: %s%s', $set['set'], null === $flag ? 'flag removed' : 'flagged '.$flag, '' === $note ? '' : '; '.$note));
        });
    }

    /**
     * @param array<mixed> $body
     */
    private function plan(array $body): MeasurePlan
    {
        $outputs = Api::text($body, 'outputs');
        $reference = Api::text($body, 'reference_output', 'out7');
        $trim = $body['trim'] ?? -20;
        if (!\is_int($trim) && !\is_float($trim)) {
            throw new \InvalidArgumentException('"trim" must be a number.');
        }
        $device = Api::text($body, 'device');

        return new MeasurePlan(
            '' === $outputs ? null : array_values(array_unique(array_map(Channel::parse(...), explode(',', $outputs)))),
            (float) $trim,
            '' === $reference ? null : Channel::parse($reference),
            Api::text($body, 'signal', 'pink'),
            Api::integer($body, 'seconds', 20),
            2.0,
            Fade::SECONDS,
            '' === $device ? $this->recorders->defaultDevice() : $device,
            Api::mics($body),
            Api::integer($body, 'reference_input', 6),
        );
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<int, array{file: string, curve: \App\Measurement\Response}>
     */
    private function calibrations(array $body, MeasurePlan $plan): array
    {
        $files = [];
        foreach (\is_array($body['cal'] ?? null) ? $body['cal'] : [] as $input => $name) {
            if (!\is_string($name) || !\in_array($name, $this->files(), true)) {
                throw new \InvalidArgumentException('"cal" names files of files/calibration/ by input.');
            }
            $files[$input] = $this->calibrations.'/'.$name;
        }

        return Calibration::files($files, $plan->channels);
    }

    /**
     * What may change a take beside the plan. The DCX2496 is read before the countdown, and a set also runs without it.
     *
     * @return array<string, mixed>
     */
    private function context(string $amp, string $note): array
    {
        try {
            $dcx = $this->port->with(static fn (Dcx $dcx): array => ['sha256' => $dcx->read()->hash()]);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $dcx = ['error' => $e->getMessage()];
        }

        return [
            'event' => $this->events->current(),
            'spots' => $this->events->spots(),
            'amp' => $amp,
            'note' => $note,
            'tuning_session' => (new Tuning($this->bridge, $this->tuning, new RigFactory($this->duplex)))->session()?->id,
            'dcx' => $dcx,
        ];
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_map(basename(...), glob($this->calibrations.'/*.txt') ?: []);
    }

    /**
     * @param array<mixed>         $body
     * @param array<string, mixed> $set
     *
     * @return array<string, mixed>
     */
    private function logged(array $body, array $set, string $line): array
    {
        $error = $this->events->note($body['time'] ?? null, 'Takes', $line);

        return ['set' => $set] + (null === $error ? [] : ['log_error' => $error]);
    }
}
