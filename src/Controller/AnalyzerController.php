<?php

namespace App\Controller;

use App\Measurement\Analyzer;
use App\Measurement\CaptureSource;
use App\Measurement\RecorderFactory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The realtime analyzer: start and stop its capture, and one frame per poll. Errors are {"error": "..."}, 400 for
 * bad parameters, 409 when no capture runs.
 */
#[Route('/api/analyzer', format: 'json')]
#[AsController]
final class AnalyzerController
{
    public function __construct(
        private readonly Analyzer $analyzer,
        private readonly RecorderFactory $recorders,
        private readonly CaptureSource $sources,
    ) {
    }

    /**
     * The status, the capture devices and the configured one.
     */
    #[Route('', methods: ['GET'])]
    public function index(): JsonResponse
    {
        return new JsonResponse($this->analyzer->status() + [
            'devices' => $this->recorders->devices(),
            'default_device' => $this->recorders->defaultDevice(),
        ]);
    }

    /**
     * {"device": "plughw:…", "mic": 1, "reference": 6 or null, "seconds": 600, "second": 2 or null}.
     */
    #[Route('/start', methods: ['POST'])]
    public function start(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!\is_array($body) || !\is_int($body['mic'] ?? null) || !(null === ($body['reference'] ?? null) || \is_int($body['reference']))) {
            return new JsonResponse(['error' => 'Send {"device", "mic", "reference"}.'], 400);
        }
        try {
            return new JsonResponse($this->analyzer->start(
                \is_string($body['device'] ?? null) && '' !== $body['device'] ? $body['device'] : $this->recorders->defaultDevice(),
                $body['mic'],
                $body['reference'] ?? null,
                \is_int($body['seconds'] ?? null) ? $body['seconds'] : Analyzer::MAX_SECONDS,
                \is_int($body['second'] ?? null) ? $body['second'] : null,
            ));
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * ?device=plughw:CARD=PCH,DEV=0: {"sources": [...], "source": "Internal Mic"} of the device's card, empty
     * sources when it has no capture source control.
     */
    #[Route('/source', methods: ['GET'])]
    public function source(Request $request): JsonResponse
    {
        return new JsonResponse($this->sources->get($request->query->getString('device', $this->recorders->defaultDevice())));
    }

    /**
     * {"device": "plughw:…", "source": "Headset Mic"}: selects the capture source of the whole card.
     */
    #[Route('/source', methods: ['POST'])]
    public function selectSource(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!\is_array($body) || !\is_string($body['device'] ?? null) || !\is_string($body['source'] ?? null)) {
            return new JsonResponse(['error' => 'Send {"device", "source"}.'], 400);
        }
        try {
            return new JsonResponse($this->sources->set($body['device'], $body['source']));
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * {"on": true}: switches "Follow measurements" on or off.
     */
    #[Route('/follow', methods: ['POST'])]
    public function follow(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!\is_array($body) || !\is_bool($body['on'] ?? null)) {
            return new JsonResponse(['error' => 'Send {"on": true or false}.'], 400);
        }

        return new JsonResponse($this->analyzer->setFollow($body['on']));
    }

    /**
     * {"source": "/…/take.wav", "mic": 2}: shows that input of a followed take.
     */
    #[Route('/select', methods: ['POST'])]
    public function select(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!\is_array($body) || !\is_string($body['source'] ?? null) || !\is_int($body['mic'] ?? null)) {
            return new JsonResponse(['error' => 'Send {"source", "mic"}.'], 400);
        }
        try {
            return new JsonResponse($this->analyzer->select($body['source'], $body['mic']));
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        }
    }

    #[Route('/stop', methods: ['POST'])]
    public function stop(): JsonResponse
    {
        $this->analyzer->stop();

        return new JsonResponse($this->analyzer->status());
    }

    /**
     * ?size=8192&window=hann&per_octave=12&delay=0&interval=0.5&impulse=0&mtw=0: asks the worker for these settings and returns its
     * newest frame (AnalyzerFrame plus seq, settings, compute_ms), {"frame": null} before the first, and the status.
     */
    #[Route('/frame', methods: ['GET'])]
    public function frame(Request $request): JsonResponse
    {
        $query = $request->query;
        try {
            return new JsonResponse(['frame' => $this->analyzer->frame(
                $query->getInt('size', 8192),
                $query->getString('window', 'hann'),
                $query->getInt('per_octave', 12),
                $query->getInt('delay'),
                (float) $query->getString('interval', '0.5'),
                $query->getBoolean('impulse'),
                $query->getBoolean('mtw'),
                $query->getInt('second'),
            ), 'status' => $this->analyzer->status()]);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 409);
        }
    }
}
