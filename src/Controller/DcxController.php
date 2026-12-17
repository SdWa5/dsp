<?php

namespace App\Controller;

use App\Dcx\Dcx;
use App\Dcx\DcxException;
use App\Dcx\DcxSheet;
use App\Dcx\SerialPort;
use App\Dcx\TtyPort;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Read-only state of the DCX2496 for the editor's DCX2496 page. The port comes from the server's configuration
 * (TtyPort::configured()), never from the request. Writes go through `sdwa5-dsp:dcx`.
 *
 * GET /api/dcx: {"port", "sha256", "state": DcxState::toArray(), "sheet": DcxSheet::of() of that state, the text the
 * page shows}, or 409 {"error"} when the device does not answer.
 */
#[AsController]
final class DcxController
{
    /**
     * @param \Closure(string): SerialPort|null $ports opens a port by device path, TtyPort by default
     */
    public function __construct(private readonly ?\Closure $ports = null)
    {
    }

    #[Route('/api/dcx', methods: ['GET'], format: 'json')]
    public function __invoke(): JsonResponse
    {
        $device = TtyPort::configured();
        $port = null !== $this->ports ? ($this->ports)($device) : new TtyPort($device, TtyPort::lockDirectory());
        try {
            $state = (new Dcx($port))->read();

            $values = $state->toArray();

            return new JsonResponse(['port' => $device, 'sha256' => $state->hash(), 'state' => $values, 'sheet' => DcxSheet::of($values)]);
        } catch (DcxException $e) {
            return new JsonResponse(['port' => $device, 'error' => $e->getMessage()], 409);
        } finally {
            $port->close();
        }
    }
}
