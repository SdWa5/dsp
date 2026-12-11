<?php

namespace App\Controller;

use App\Measurement\MeasurementState;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The measurement state light: {"measuring": true, "captures": [{"pid", "command"}]} while anything records.
 */
#[AsController]
final class MeasuringController
{
    public function __construct(private readonly MeasurementState $state)
    {
    }

    #[Route('/api/measuring', methods: ['GET'], format: 'json')]
    public function __invoke(): JsonResponse
    {
        return new JsonResponse($this->state->status());
    }
}
