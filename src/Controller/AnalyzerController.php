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
     * {"device": "plughw:…", "mics": [1, 2, 3], "reference": 6 or null, "seconds": 600}; "mic": 1 stands for
     * "mics": [1].
     */
    #[Route('/start', methods: ['POST'])]
    public function start(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        $mics = \is_array($body) ? self::mics($body) : null;
        if (!\is_array($body) || null === $mics || !(null === ($body['reference'] ?? null) || \is_int($body['reference']))) {
            return new JsonResponse(['error' => 'Send {"device", "mics", "reference"}.'], 400);
        }
        try {
            return new JsonResponse($this->analyzer->start(
                \is_string($body['device'] ?? null) && '' !== $body['device'] ? $body['device'] : $this->recorders->defaultDevice(),
                $mics,
                $body['reference'] ?? null,
                \is_int($body['seconds'] ?? null) ? $body['seconds'] : Analyzer::MAX_SECONDS,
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
     * {"source": "/…/take.wav", "mics": [1, 2]}: shows these inputs of a followed take; "mic": 2 stands for
     * "mics": [2], and without either every mic of the take shows.
     */
    #[Route('/select', methods: ['POST'])]
    public function select(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        $any = \is_array($body) && !\array_key_exists('mics', $body) && !\array_key_exists('mic', $body);
        $mics = \is_array($body) ? self::mics($body) : null;
        if (!\is_array($body) || !\is_string($body['source'] ?? null) || (null === $mics && !$any)) {
            return new JsonResponse(['error' => 'Send {"source", "mics"}.'], 400);
        }
        try {
            return new JsonResponse($this->analyzer->select($body['source'], $mics));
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
     * ?size=8192&window=hann&per_octave=12&delay=0&delays=1:120,2:96&interval=0.5: asks the worker for these settings
     * and returns its newest frame (freqs, one entry per mic, seq, settings, compute_ms), {"frame": null} before the
     * first, and the status. delay is removed from every mic, delays per input instead of it.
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
                self::delays($query->getString('delays')),
            ), 'status' => $this->analyzer->status()]);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 409);
        }
    }

    /**
     * The mic inputs of a body: "mics" as a list of integers, or "mic" as one; null for neither or a bad value.
     *
     * @param array<mixed> $body
     *
     * @return list<int>|null
     */
    private static function mics(array $body): ?array
    {
        $mics = $body['mics'] ?? null;
        if (\is_array($mics) && array_is_list($mics) && [] !== $mics && $mics === array_filter($mics, 'is_int')) {
            return $mics;
        }

        return null === $mics && \is_int($body['mic'] ?? null) ? [$body['mic']] : null;
    }

    /**
     * "1:120,2:96" as [1 => 120, 2 => 96]; Analyzer::settings() checks the ranges.
     *
     * @return array<int, int>
     */
    private static function delays(string $text): array
    {
        $delays = [];
        foreach ('' === $text ? [] : explode(',', $text) as $pair) {
            if (1 !== preg_match('/^(\d{1,2}):(\d{1,6})$/', trim($pair), $match)) {
                throw new \InvalidArgumentException('Send delays as input:samples pairs, e.g. 1:120,2:96.');
            }
            $delays[(int) $match[1]] = (int) $match[2];
        }

        return $delays;
    }
}
