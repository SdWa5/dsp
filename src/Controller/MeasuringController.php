<?php

namespace App\Controller;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Countdown\CountdownFactory;
use App\Measurement\MeasurementState;
use App\Measurement\Playback;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The measurement state light: {"measuring", "listening", "captures": [{"pid", "command", "analyzer"}]}, see
 * MeasurementState::status(), and "restore" with the start time of a measurement that was cut off and left the device
 * changed, else null, and "countdown" with the countdown before a take and the take itself while they run, else null,
 * for the editor's overlay (CountdownState::current()). POST /api/measuring/restore puts the device back as
 * sdwa5-dsp:measure --restore does.
 */
#[Route('/api/measuring', format: 'json')]
#[AsController]
final class MeasuringController
{
    private const WAIT = 5.0;

    public function __construct(
        private readonly MeasurementState $state,
        private readonly BridgeClient $bridge,
        private readonly ?CountdownFactory $countdowns = null,
    ) {
    }

    #[Route('', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return new JsonResponse($this->state->status() + [
            'restore' => (new Playback($this->bridge))->pending(),
            'countdown' => $this->countdowns?->state()->current(),
        ]);
    }

    /**
     * {"time": "..."} names the measurement as GET did, so that an old page never replays another one. Answers
     * {"restored": true}, or false when there was nothing to put back, and waits WAIT seconds at most for a lost
     * device, since the call holds one of the few PHP-FPM workers.
     */
    #[Route('/restore', methods: ['POST'])]
    public function restore(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!\is_array($body) || !\is_string($body['time'] ?? null)) {
            return new JsonResponse(['error' => 'Name the measurement by its "time".'], 400);
        }
        try {
            return new JsonResponse(['restored' => null !== (new Playback($this->bridge, self::WAIT, self::WAIT))->recover($body['time'])]);
        } catch (BridgeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], \in_array($e->getCode(), [400, 409, 503, 504], true) ? $e->getCode() : 500);
        } catch (\RuntimeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }
}
