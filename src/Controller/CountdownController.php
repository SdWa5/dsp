<?php

namespace App\Controller;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Countdown\CountdownFactory;
use App\Countdown\CountdownSettings;
use App\Measurement\Interrupted;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The countdown before takes and the chimes after them, as sdwa5-dsp:tune, sdwa5-dsp:measure, the tuning page and
 * sdwa5-dsp:countdown use them. GET answers {"settings", "defaults", "speech"} with speech true when espeak-ng or
 * spd-say is installed, POST stores some settings ({"lead": 30, …}, see CountdownSettings) and POST /test plays the
 * countdown once, blocking for its length. POST /cancel {"id": "..."} is the overlay's Cancel button: it stops the run
 * of that id (see CountdownState), the countdown before the take plays or the take itself, and answers
 * {"cancelled": false} when the run is already over. Errors are {"error": "..."}, 400 for a bad setting, 409 while a
 * recording or another measurement runs.
 */
#[Route('/api/countdown', format: 'json')]
#[AsController]
final class CountdownController
{
    /** Seconds the test may take beyond the countdown: the PA setup, the end chimes and the restore */
    private const SPARE = 60;

    public function __construct(
        private readonly CountdownFactory $countdowns,
        private readonly BridgeClient $bridge,
    ) {
    }

    #[Route('', methods: ['GET'])]
    public function index(): JsonResponse
    {
        return $this->call(fn (): array => $this->describe($this->countdowns->settings()));
    }

    #[Route('', methods: ['POST'])]
    public function save(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): array {
            $settings = $this->countdowns->settings()->with(self::body($request));
            $this->countdowns->save($settings);

            return $this->describe($settings);
        });
    }

    /**
     * Plays the stored countdown once, see CountdownPlayer::test(), and answers its lines as "log".
     */
    #[Route('/test', methods: ['POST'])]
    public function test(): JsonResponse
    {
        return $this->call(function (): array {
            $settings = $this->countdowns->settings();
            set_time_limit(max($settings->lead, (int) array_sum($settings->gaps)) + self::SPARE);
            $log = [];
            $this->countdowns->create($this->bridge, $settings, null, static function (string $line) use (&$log): void {
                $log[] = $line;
            })->test();

            return ['played' => true, 'log' => $log];
        });
    }

    #[Route('/cancel', methods: ['POST'])]
    public function cancel(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): array {
            $id = self::body($request)['id'] ?? null;
            if (!\is_string($id) || '' === $id) {
                throw new \InvalidArgumentException('Name the countdown by its "id".');
            }

            return ['cancelled' => $this->countdowns->state()->cancel($id)];
        });
    }

    /**
     * @return array{settings: array<string, mixed>, defaults: array<string, mixed>, speech: bool}
     */
    private function describe(CountdownSettings $settings): array
    {
        return ['settings' => $settings->toArray(), 'defaults' => (new CountdownSettings())->toArray(), 'speech' => $this->countdowns->speechAvailable()];
    }

    /**
     * @param \Closure(): array<string, mixed> $call
     */
    private function call(\Closure $call): JsonResponse
    {
        try {
            return new JsonResponse($call());
        } catch (BridgeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], \in_array($e->getCode(), [400, 409, 503, 504], true) ? $e->getCode() : 500);
        } catch (\InvalidArgumentException|\OutOfRangeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        } catch (Interrupted|\RuntimeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * @return array<mixed>
     */
    private static function body(Request $request): array
    {
        $body = json_decode($request->getContent(), true);
        if (!\is_array($body) || ([] !== $body && array_is_list($body))) {
            throw new \InvalidArgumentException('The body must be a JSON object of countdown settings.');
        }

        return $body;
    }
}
