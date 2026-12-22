<?php

namespace App\Controller;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Event\EventStore;
use App\Preset\MatrixPreset;
use App\Preset\PresetLibrary;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The preset files on the server for the 8x8: list, compare and write. Files are named, never given as a path. The
 * DCX2496 files are listed here and written by /api/dcx.
 *
 * Errors are {"error"}, with "backup" once a write saved one: 400 for a wrong request, 409 while a take runs or a
 * device waits to be put back.
 */
#[Route('/api/presets', format: 'json')]
#[AsController]
final readonly class PresetController
{
    public function __construct(
        private BridgeClient $bridge,
        private MatrixPreset $matrix,
        private PresetLibrary $presets,
        private EventStore $events,
    ) {
    }

    /**
     * {"matrix": [names], "dcx": [names], "backups": [files of the 8x8 in var/presets/]}.
     */
    #[Route('', methods: ['GET'])]
    public function files(): JsonResponse
    {
        return new JsonResponse([
            'matrix' => $this->presets->names(PresetLibrary::MATRIX),
            'dcx' => $this->presets->names(PresetLibrary::DCX),
            'backups' => $this->matrix->backups(),
        ]);
    }

    /**
     * A file of the list as a download, by its name with the suffix. 404 for any other name.
     */
    #[Route('/file/{name}', methods: ['GET'])]
    public function file(string $name): BinaryFileResponse|JsonResponse
    {
        $suffix = str_ends_with($name, PresetLibrary::DCX) ? PresetLibrary::DCX : PresetLibrary::MATRIX;
        try {
            $path = $this->presets->path(str_ends_with($name, $suffix) ? substr($name, 0, -\strlen($suffix)) : '', $suffix);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => \sprintf('There is no preset file "%s".', $name)], 404);
        }

        return (new BinaryFileResponse($path, headers: ['Content-Type' => 'application/octet-stream']))
            ->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    /**
     * {"preset": name} or {"backup": name}: {"differences": [paths]} between that file and the device.
     */
    #[Route('/preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $backup = null;

        return $this->call(fn (): array => ['differences' => $this->matrix->compare($this->bridge, $this->dump(self::body($request))[1])], $backup);
    }

    /**
     * The body of the preview, with "time" to log it: writes the file and answers {"backup", "differences"}, those that
     * remain. A log that fails is "log_error".
     */
    #[Route('/apply', methods: ['POST'])]
    public function apply(Request $request): JsonResponse
    {
        $backup = null;

        return $this->call(function () use ($request, &$backup): array {
            $body = self::body($request);
            [$name, $dump] = $this->dump($body);
            $differences = $this->matrix->apply($this->bridge, $dump, $backup)['differences'];
            $saved = basename((string) $backup);
            $logError = $this->events->note($body['time'] ?? null, '8x8', \sprintf('%s written, %d difference(s) left, undo %s', $name, \count($differences), $saved));

            return ['backup' => $saved, 'differences' => $differences] + (null === $logError ? [] : ['log_error' => $logError]);
        }, $backup);
    }

    /**
     * @param array<mixed> $body
     *
     * @return array{string, string} name and content
     */
    private function dump(array $body): array
    {
        $sources = array_keys(array_intersect_key($body, ['preset' => true, 'backup' => true]));
        $name = 1 === \count($sources) ? $body[$sources[0]] : null;
        if (!\is_string($name) || '' === $name) {
            throw new \InvalidArgumentException('Name one of "preset" and "backup".');
        }
        $file = 'preset' === $sources[0] ? $this->presets->path($name, PresetLibrary::MATRIX) : $this->matrix->backupPath($name);

        return [$name, (string) file_get_contents($file)];
    }

    /**
     * @param \Closure(): array<string, mixed> $call
     * @param string|null                      $backup set by a write once its backup is saved
     */
    private function call(\Closure $call, ?string &$backup): JsonResponse
    {
        try {
            return new JsonResponse($call());
        } catch (BridgeException $e) {
            $code = \in_array($e->getCode(), [400, 409, 503, 504], true) ? $e->getCode() : 500;
            $error = $e->getMessage();
        } catch (\InvalidArgumentException|\LengthException $e) {
            $code = 400;
            $error = $e->getMessage();
        } catch (\RuntimeException $e) {
            $code = 500;
            $error = $e->getMessage();
        }

        return new JsonResponse(['error' => $error] + (null === $backup ? [] : ['backup' => basename($backup)]), $code);
    }

    /**
     * @return array<mixed>
     */
    private static function body(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('The body must be a JSON object.', 0, $e);
        }
    }
}
