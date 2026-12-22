<?php

namespace App\Controller;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Dcx\Dcx;
use App\Dcx\DcxException;
use App\Dcx\DcxFile;
use App\Dcx\DcxPlan;
use App\Dcx\DcxSheet;
use App\Dcx\DcxWriter;
use App\Dcx\SerialPort;
use App\Dcx\TtyPort;
use App\Event\EventStore;
use App\Measurement\Playback;
use App\Preset\PresetLibrary;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The DCX2496 for the editor: read, preview a write, write and save. The port comes from the server's configuration
 * (TtyPort::configured()), never from the request, and files are named, never given as a path. Writes plan like
 * `sdwa5-dsp:dcx` through DcxWriter.
 *
 * Errors are {"port", "error"}: 409 when the device does not answer, changed since the preview or a take runs, 400 for
 * a wrong request.
 */
#[Route('/api/dcx', format: 'json')]
#[AsController]
final class DcxController
{
    /**
     * @param \Closure(string): SerialPort|null $ports opens a port by device path, TtyPort by default
     */
    public function __construct(
        private readonly BridgeClient $bridge,
        private readonly DcxWriter $writer,
        private readonly PresetLibrary $presets,
        private readonly EventStore $events,
        private readonly ?\Closure $ports = null,
    ) {
    }

    /**
     * {"port", "sha256", "state": DcxState::toArray(), "sheet": DcxSheet::of() of that state, the text the page shows}.
     */
    #[Route('', methods: ['GET'])]
    public function read(): JsonResponse
    {
        return $this->call(static function (Dcx $dcx): array {
            $state = $dcx->read();
            $values = $state->toArray();

            return ['port' => $dcx->port()->describe(), 'sha256' => $state->hash(), 'state' => $values, 'sheet' => DcxSheet::of($values)];
        });
    }

    /**
     * What preview and write take by name: {"presets": [names in files/presets/], "backups": [files in var/dcx/]}.
     */
    #[Route('/files', methods: ['GET'])]
    public function files(): JsonResponse
    {
        return new JsonResponse(['presets' => $this->presets->names(PresetLibrary::DCX), 'backups' => $this->writer->backups()]);
    }

    /**
     * {"preset": name}, {"backup": name} or {"values": ["out1.gain=-3"]}, with "any_target": true for a file from
     * another port or device id. Answers {"sha256": of the state now, "changes": [{"path", "now", "write"}], "links"}.
     */
    #[Route('/preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        return $this->call(function (Dcx $dcx) use ($request): array {
            $plan = $this->plan($dcx, self::body($request));

            return ['sha256' => $plan->current->hash(), 'changes' => $plan->rows(), 'links' => $plan->links()];
        });
    }

    /**
     * The body of the preview plus its "sha256": saves a backup, writes and reads back. Answers {"sha256", "sheet",
     * "backup", "changes"}. An error after the backup names it too. With "time", the browser's time of day, the write is
     * logged in the open event; a log that fails is the "log_error" of an answer that still counts as written.
     */
    #[Route('/write', methods: ['POST'])]
    public function write(Request $request): JsonResponse
    {
        $backup = null;

        return $this->call(function (Dcx $dcx) use ($request, &$backup): array {
            $body = self::body($request);

            return (new Playback($this->bridge))->exclusive(function () use ($dcx, $body, &$backup): array {
                $plan = $this->plan($dcx, $body);
                if ($plan->current->hash() !== ($body['sha256'] ?? null)) {
                    throw new DcxException('The DCX2496 changed since the preview. Preview again.');
                }
                if ([] === $plan->changes) {
                    throw new \InvalidArgumentException('The DCX2496 already holds that state.');
                }
                $backup = basename($this->writer->backup($dcx, $plan));
                $state = $dcx->restore($plan->target, $plan->current)['state'];

                $logError = $this->events->note($body['time'] ?? null, 'DCX', \sprintf('%d value(s), sha256 %s, undo %s', \count($plan->rows()), substr($state->hash(), 0, 8), $backup));

                return ['sha256' => $state->hash(), 'sheet' => DcxSheet::of($state->toArray()), 'backup' => $backup, 'changes' => $plan->rows()]
                    + (null === $logError ? [] : ['log_error' => $logError]);
            });
        }, $backup);
    }

    /**
     * {"name": "2026-12-19-krampustek"}: saves the state to files/presets/, never over an existing file.
     */
    #[Route('/save', methods: ['POST'])]
    public function save(Request $request): JsonResponse
    {
        return $this->call(function (Dcx $dcx) use ($request): array {
            $name = self::name(self::body($request), 'name');
            $file = $this->presets->free($name, PresetLibrary::DCX);
            $state = $dcx->read();
            DcxFile::save($state, $dcx, $file);

            return ['name' => $name, 'sha256' => $state->hash()];
        });
    }

    /**
     * @param array<mixed> $body
     */
    private function plan(Dcx $dcx, array $body): DcxPlan
    {
        $sources = array_keys(array_intersect_key($body, ['preset' => true, 'backup' => true, 'values' => true]));
        if (1 !== \count($sources)) {
            throw new \InvalidArgumentException('Name one of "preset", "backup" and "values".');
        }
        if ('values' === $sources[0]) {
            return $this->writer->values($dcx, \is_array($body['values']) ? $body['values'] : throw new \InvalidArgumentException('"values" must be a list such as ["out1.gain=-3"].'));
        }
        $name = self::name($body, (string) $sources[0]);

        return $this->writer->file(
            $dcx,
            'preset' === $sources[0] ? $this->presets->path($name, PresetLibrary::DCX) : $this->writer->backupPath($name),
            true === ($body['any_target'] ?? false),
        );
    }

    /**
     * Opens the port for one call and turns errors into answers.
     *
     * @param \Closure(Dcx): array<string, mixed> $call
     * @param string|null                         $backup set by a write once its backup is saved
     */
    private function call(\Closure $call, ?string &$backup = null): JsonResponse
    {
        $device = TtyPort::configured();
        $port = null !== $this->ports ? ($this->ports)($device) : new TtyPort($device, TtyPort::lockDirectory());
        try {
            return new JsonResponse($call(new Dcx($port)));
        } catch (DcxException $e) {
            $error = $e->getMessage();
            if (DcxException::WRITE === $e->getCode()) {
                $error .= ' The muted outputs stay muted until a write succeeds.';
            }

            return new JsonResponse(['port' => $device, 'error' => $error] + (null === $backup ? [] : ['backup' => $backup]), 409);
        } catch (BridgeException $e) {
            $code = \in_array($e->getCode(), [400, 409, 503, 504], true) ? $e->getCode() : 500;

            return new JsonResponse(['port' => $device, 'error' => $e->getMessage()], $code);
        } catch (\InvalidArgumentException|\OutOfRangeException $e) {
            return new JsonResponse(['port' => $device, 'error' => $e->getMessage()], 400);
        } finally {
            $port->close();
        }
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

    /**
     * @param array<mixed> $body
     */
    private static function name(array $body, string $key): string
    {
        $name = $body[$key] ?? null;
        if (!\is_string($name) || '' === $name) {
            throw new \InvalidArgumentException(\sprintf('"%s" must be a text.', $key));
        }

        return $name;
    }
}
