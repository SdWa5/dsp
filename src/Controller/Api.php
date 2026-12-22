<?php

namespace App\Controller;

use App\Bridge\BridgeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the JSON routes of the Event page's measurements share: reading a body and turning exceptions into {"error"}.
 */
final class Api
{
    /**
     * 400 for a wrong request, 409 without an open event or while another measurement runs, else 500.
     *
     * @param \Closure(): array<string, mixed> $call
     */
    public static function call(\Closure $call): JsonResponse
    {
        try {
            return new JsonResponse($call());
        } catch (BridgeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], \in_array($e->getCode(), [400, 409, 503, 504], true) ? $e->getCode() : 500);
        } catch (\InvalidArgumentException|\OutOfRangeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 409 === $e->getCode() ? 409 : 500);
        }
    }

    /**
     * @return array<mixed>
     */
    public static function body(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('The body must be a JSON object.', 0, $e);
        }
    }

    /**
     * @param array<mixed> $body
     */
    public static function text(array $body, string $key, string $default = ''): string
    {
        $value = $body[$key] ?? $default;

        return \is_string($value) ? trim($value) : throw new \InvalidArgumentException(\sprintf('"%s" must be a text.', $key));
    }

    /**
     * @param array<mixed> $body
     */
    public static function integer(array $body, string $key, int $default): int
    {
        $value = $body[$key] ?? $default;

        return \is_int($value) ? $value : throw new \InvalidArgumentException(\sprintf('"%s" must be a whole number.', $key));
    }

    /**
     * The inputs of the mics, "mics": [1, 2, 3].
     *
     * @param array<mixed> $body
     *
     * @return non-empty-list<int>
     */
    public static function mics(array $body): array
    {
        $mics = [];
        foreach (\is_array($body['mics'] ?? null) ? $body['mics'] : [] as $mic) {
            $mics[] = \is_int($mic) ? $mic : throw new \InvalidArgumentException('"mics" must be a list of inputs such as [1, 2, 3].');
        }

        return [] === $mics ? throw new \InvalidArgumentException('Name one mic at least.') : $mics;
    }
}
