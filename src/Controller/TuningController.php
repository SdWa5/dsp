<?php

namespace App\Controller;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Countdown\CountdownFactory;
use App\Countdown\CountdownPlayer;
use App\Event\EventStore;
use App\Measurement\Duplex;
use App\Measurement\Interrupt;
use App\Measurement\RecorderFactory;
use App\Tuning\DirectSet;
use App\Tuning\Dsp;
use App\Tuning\Live;
use App\Tuning\RigFactory;
use App\Tuning\Shot;
use App\Tuning\Tuning;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The system tuning of the browser editor, the same session as sdwa5-dsp:tune: start, check, one proposal per
 * step, apply, verify, revert. A request that measures blocks for the take; meanwhile the page polls live for the
 * spectrum. Errors are {"error": "..."} as in the AutoEqController, 409 while another measurement runs. A request
 * that takes counts down before its first take and chimes after it as the countdown settings say (CountdownPlayer);
 * the overlay's Cancel stops the countdown or the take through the Interrupt of the request's rigs.
 */
#[Route('/api/tuning', format: 'json')]
#[AsController]
final class TuningController
{
    private const STEPS = ['eq', 'level', 'align', 'phase', 'system'];
    private const TIME_LIMIT = 600;

    private readonly Tuning $tuning;
    private readonly Interrupt $interrupt;
    private ?CountdownPlayer $countdown = null;

    public function __construct(
        private readonly BridgeClient $bridge,
        #[Autowire('%sdwa5_dsp.tuning_dir%')]
        private readonly string $directory,
        Duplex $duplex,
        private readonly RecorderFactory $recorders,
        private readonly CountdownFactory $countdowns,
        private readonly EventStore $events,
        #[Autowire('%sdwa5_dsp.calibration_dir%')]
        private readonly string $calibrations,
    ) {
        $this->interrupt = new Interrupt();
        // Built on the first take, so a request that takes nothing never reads the countdown settings
        $this->tuning = new Tuning($bridge, $directory, new RigFactory($duplex, $this->interrupt, $recorders), function (string $name, ?float $seconds): void {
            $settings = $this->countdowns->settings();
            // The request's limit starts again with the countdown, so the takes keep all of it
            set_time_limit(self::TIME_LIMIT + $settings->lead);
            $this->countdown = $this->countdowns->create($this->bridge, $settings, $this->interrupt);
            $this->countdown->start($name, $seconds);
        });
    }

    /**
     * The session, the capture devices with the configured one, the number of the last live event, and what the setup
     * form offers: the open event, the calibration files, newest first, and the event's target curves target-*.txt, each
     * {"name", "path"}.
     */
    #[Route('', methods: ['GET'])]
    public function index(): JsonResponse
    {
        return new JsonResponse([
            'session' => $this->tuning->session()?->toArray(),
            'rigs' => ['laptop', 'device'],
            'devices' => $this->recorders->devices(),
            'device' => $this->recorders->defaultDevice(),
            'live' => Live::read(Tuning::livePath($this->directory), 0)['seq'],
            'event' => $this->events->current(),
            'calibrations' => self::files($this->calibrations.'/*.txt'),
            'targets' => null === $this->events->current() ? [] : self::files($this->events->directory().'/target-*.txt'),
        ]);
    }

    /**
     * {"rig": {"rig": "laptop", "playback": …, "capture": …, "mic_channel": 1, "map": {"out1": 1}}, "groups":
     * {"low": "out1", "high": "out2,out3"}, "bands": [3, 2, 2], "target": "flat"}. The rig keys are those of
     * RigFactory::create(); "mic_channels": [1, 2, 3] instead of "mic_channel" records several mics per shot;
     * "cal": {"2": "<absolute path>"} corrects mic input 2 with a calibration file before the mics are averaged;
     * "dsps" adds DSPs from DSP 2, each {"socket", "reference_input",
     * "reference_output"}, {"dcx", "id"} or a text as for --dsp (RigFactory::dsps()), whose outputs groups name as
     * "dsp2:out1". Backs up the device and replaces a session that changed nothing.
     */
    #[Route('/start', methods: ['POST'])]
    public function start(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): array {
            $body = self::body($request);
            $rig = $body['rig'] ?? null;
            if (!\is_array($rig) || [] === $rig) {
                throw new \InvalidArgumentException('"rig" must be an object such as {"rig": "laptop"}.');
            }
            if (\is_array($rig['dsps'] ?? null)) {
                $rig['dsps'] = array_map(static fn (mixed $dsp): mixed => \is_string($dsp) ? RigFactory::dsps([$dsp])[0] : $dsp, $rig['dsps']);
            }
            $groups = [];
            foreach ((array) ($body['groups'] ?? []) as $name => $outputs) {
                if (!\is_string($name) || !preg_match('/^[a-z0-9_-]+$/', $name) || !\is_string($outputs)) {
                    throw new \InvalidArgumentException('"groups" maps names such as low to outputs such as "out1,out2".');
                }
                $groups[$name] = Shot::parse($outputs)->outputs;
            }
            if ([] === $groups) {
                throw new \InvalidArgumentException('Name one group at least.');
            }
            $bands = $body['bands'] ?? [3, 2, 2];
            if (!\is_array($bands) || 3 !== \count($bands) || [] !== array_filter($bands, static fn (mixed $n): bool => !\is_int($n))) {
                throw new \InvalidArgumentException('"bands" takes three counts such as [3, 2, 2].');
            }
            /** @var array{int, int, int} $bands */
            $bands = array_values($bands);
            /** @var array<string, mixed> $rig */
            $session = $this->tuning->start($rig, $groups, $bands, self::string($body, 'target', 'flat'));

            return ['session' => $session->toArray()];
        });
    }

    /**
     * Step 1, {"expect": {"Out1": "low"}}: every output alone, one row per output; with several mics also "mics"
     * (the rows of every further mic) and "spread" (arrival spread per output in ms), and "warnings" when the take has
     * any, see Tuning::check(). Like propose and verify it takes
     * the optional "session", see own().
     */
    #[Route('/check', methods: ['POST'])]
    public function check(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): array {
            set_time_limit(self::TIME_LIMIT);
            $body = $this->own($request);
            $expect = [];
            foreach ((array) ($body['expect'] ?? []) as $output => $side) {
                if (!\is_string($output) || !\in_array($side, ['low', 'high'], true)) {
                    throw new \InvalidArgumentException('"expect" maps outputs such as Out1 to low or high.');
                }
                $expect[Dsp::label(Dsp::parse($output))] = $side;
            }
            $result = $this->tuning->check($expect);

            return ['rows' => $result['rows']] + array_intersect_key($result, ['mics' => true, 'spread' => true, 'warnings' => true]) + ['take' => $result['set']->toArray(), 'session' => $this->tuning->session()?->toArray()];
        });
    }

    /**
     * Step 2: the current gain of every output of every group in dB.
     */
    #[Route('/gains', methods: ['GET'])]
    public function gains(): JsonResponse
    {
        return $this->call(fn (): array => ['gains' => $this->tuning->gains()]);
    }

    /**
     * Steps 3 to 7 measure and propose: eq {"group"}, level {"a", "b", "offset"}, align {"a", "b", "runs", "from",
     * "to"}, phase {"a", "b", "from", "to"}, system {}. "from" and "to" in Hz replace the automatic region, see
     * Tuning::align().
     */
    #[Route('/propose/{step}', methods: ['POST'])]
    public function propose(string $step, Request $request): JsonResponse
    {
        return $this->call(function () use ($step, $request): array {
            if (!\in_array($step, self::STEPS, true)) {
                throw new \InvalidArgumentException(\sprintf('Unknown step "%s", expected one of %s.', $step, implode(', ', self::STEPS)));
            }
            set_time_limit(self::TIME_LIMIT);
            $body = $this->own($request);
            $proposal = match ($step) {
                'eq' => $this->tuning->equalise(self::string($body, 'group', '')),
                'level' => $this->tuning->level(self::string($body, 'a', ''), self::string($body, 'b', ''), self::float($body, 'offset', 0.0)),
                'align' => $this->tuning->align(self::string($body, 'a', ''), self::string($body, 'b', ''), runs: self::whole($body, 'runs', 1), from: self::hz($body, 'from'), to: self::hz($body, 'to')),
                'phase' => $this->tuning->phase(self::string($body, 'a', ''), self::string($body, 'b', ''), from: self::hz($body, 'from'), to: self::hz($body, 'to')),
                default => $this->tuning->system(),
            };

            return ['proposal' => $proposal, 'session' => $this->tuning->session()?->toArray()];
        });
    }

    /**
     * {"step": "align", "values": {"outputs.1.delay": 6}}: changes values of the proposal before apply and predicts
     * anew; {} restores the proposal. Values are raw integers or booleans.
     */
    #[Route('/edit', methods: ['POST'])]
    public function edit(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): array {
            $body = self::body($request);
            $proposal = $this->tuning->edit(self::string($body, 'step', ''), self::values($body));

            return ['proposal' => $proposal, 'session' => $this->tuning->session()?->toArray()];
        });
    }

    /**
     * {"step": "align"}: writes the proposal and returns the values read back.
     */
    #[Route('/apply', methods: ['POST'])]
    public function apply(Request $request): JsonResponse
    {
        return $this->call(fn (): array => ['applied' => $this->tuning->apply(self::string(self::body($request), 'step', '')), 'session' => $this->tuning->session()?->toArray()]);
    }

    /**
     * {"step": "align"}: measures the step again against its prediction.
     */
    #[Route('/verify', methods: ['POST'])]
    public function verify(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): array {
            set_time_limit(self::TIME_LIMIT);

            return ['verify' => $this->tuning->verify(self::string($this->own($request), 'step', '')), 'session' => $this->tuning->session()?->toArray()];
        });
    }

    /**
     * Writes the backup value of every path an applied proposal changed.
     */
    #[Route('/revert', methods: ['POST'])]
    public function revert(): JsonResponse
    {
        return $this->call(fn (): array => ['reverted' => $this->tuning->revert(), 'session' => $this->tuning->session()?->toArray()]);
    }

    /**
     * {"values": {"outputs.2.gain": 270}}: writes raw values beside the steps, in the session's list of changes, so
     * revert covers them. Answers each {"path", "before", "after", "now"}; takes the optional "session", see own().
     */
    #[Route('/set', methods: ['POST'])]
    public function set(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): array {
            $body = $this->own($request);
            if ([] === $values = self::values($body)) {
                throw new \InvalidArgumentException('Name at least one setting in "values".');
            }
            $session = $this->tuning->session();
            if (null === $session) {
                throw new BridgeException('No tuning session. Start one first.', 409);
            }
            ['changes' => $changes, 'missing' => $missing] = DirectSet::run($this->bridge, $this->tuning, $values);
            if ([] !== $missing) {
                throw new BridgeException(\sprintf('Not on the device: %s.', implode(', ', $missing)), 502);
            }

            return ['changes' => $changes, 'session' => $this->tuning->session()?->toArray()];
        });
    }

    /**
     * Ends the session with its changes, see Tuning::keep(). Answers the name of the kept session file and the backup;
     * takes the optional "session", see own().
     */
    #[Route('/keep', methods: ['POST'])]
    public function keep(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): array {
            $this->own($request);
            $backup = $this->tuning->session()?->backup;

            return ['kept' => $this->tuning->keep(), 'backup' => $backup, 'session' => null];
        });
    }

    #[Route('/discard', methods: ['POST'])]
    public function discard(): JsonResponse
    {
        return $this->call(function (): array {
            $this->tuning->discard();

            return ['session' => null];
        });
    }

    /**
     * ?since=<seq>: the live events after that number, see Live.
     */
    #[Route('/live', methods: ['GET'])]
    public function live(Request $request): JsonResponse
    {
        $since = $request->query->getString('since', '0');
        if (!preg_match('/^\d+$/', $since)) {
            return new JsonResponse(['error' => '"since" must be a whole number.'], 400);
        }

        return new JsonResponse(Live::read(Tuning::livePath($this->directory), (int) $since));
    }

    /**
     * @param \Closure(): array<string, mixed> $call
     */
    private function call(\Closure $call): JsonResponse
    {
        try {
            return new JsonResponse($call());
        } catch (BridgeException $e) {
            $code = \in_array($e->getCode(), [400, 409, 502, 503, 504], true) ? $e->getCode() : 500;

            return new JsonResponse(['error' => $e->getMessage()], $code);
        } catch (\InvalidArgumentException|\LengthException|\JsonException|\OutOfRangeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        } finally {
            $this->countdown?->end();
            $this->countdown = null;
        }
    }

    /**
     * @return list<array{name: string, path: string}> newest first
     */
    private static function files(string $pattern): array
    {
        $times = [];
        foreach (glob($pattern) ?: [] as $path) {
            $times[$path] = (int) @filemtime($path);
        }
        arsort($times);

        return array_map(static fn (string $path): array => ['name' => basename($path), 'path' => $path], array_keys($times));
    }

    /**
     * The body of a request that plays noise. Its optional "session" is the id of the session the page asked about,
     * and a 409 answers when another browser replaced that one, since outputs and level may differ.
     *
     * @return array<mixed>
     */
    private function own(Request $request): array
    {
        $body = self::body($request);
        if (isset($body['session']) && $body['session'] !== $this->tuning->session()?->id) {
            throw new BridgeException('The tuning session was replaced meanwhile. Reload the page.', 409);
        }

        return $body;
    }

    /**
     * @return array<mixed>
     */
    private static function body(Request $request): array
    {
        if ('' === $request->getContent()) {
            return [];
        }
        try {
            return $request->toArray();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('The body must be a JSON object.', 0, $e);
        }
    }

    /**
     * "values": raw integers or booleans by setting.
     *
     * @param array<mixed> $body
     *
     * @return array<string, bool|int>
     */
    private static function values(array $body): array
    {
        $values = [];
        foreach (\is_array($body['values'] ?? null) ? $body['values'] : [null] as $path => $value) {
            if (!\is_string($path) || (!\is_int($value) && !\is_bool($value))) {
                throw new \InvalidArgumentException('"values" must be an object of settings and raw integer or boolean values, such as {"outputs.1.delay": 6}.');
            }
            $values[$path] = $value;
        }

        return $values;
    }

    /**
     * @param array<mixed> $body
     */
    private static function whole(array $body, string $key, int $default): int
    {
        $value = $body[$key] ?? $default;
        if (\is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (!\is_int($value)) {
            throw new \InvalidArgumentException(\sprintf('"%s" must be a whole number.', $key));
        }

        return $value;
    }

    /**
     * @param array<mixed> $body
     */
    private static function float(array $body, string $key, float $default): float
    {
        $value = $body[$key] ?? $default;
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException(\sprintf('"%s" must be a number.', $key));
        }

        return (float) $value;
    }

    /**
     * An optional frequency in Hz, null when absent; the range is Align::check()'s.
     *
     * @param array<mixed> $body
     */
    private static function hz(array $body, string $key): ?float
    {
        $value = $body[$key] ?? null;
        if (null !== $value && !is_numeric($value)) {
            throw new \InvalidArgumentException(\sprintf('"%s" must be a frequency in Hz.', $key));
        }

        return null === $value ? null : (float) $value;
    }

    /**
     * @param array<mixed> $body
     */
    private static function string(array $body, string $key, string $default): string
    {
        $value = $body[$key] ?? $default;
        if (!\is_string($value) || '' === trim($value)) {
            throw new \InvalidArgumentException(\sprintf('"%s" must be a text.', $key));
        }

        return trim($value);
    }
}
