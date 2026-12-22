<?php

namespace App\Dcx;

/**
 * Opens the DCX2496 of the server's configuration (TtyPort::configured()) for one piece of work.
 */
final readonly class DcxPort
{
    /**
     * @param \Closure(string): SerialPort|null $ports opens a port by device path, TtyPort by default
     */
    public function __construct(private ?\Closure $ports = null)
    {
    }

    /**
     * Runs $work and closes the port afterwards, also when it throws.
     *
     * @template T
     *
     * @param \Closure(Dcx): T $work
     *
     * @return T
     */
    public function with(\Closure $work): mixed
    {
        $device = TtyPort::configured();
        $port = null !== $this->ports ? ($this->ports)($device) : new TtyPort($device, TtyPort::lockDirectory());
        try {
            return $work(new Dcx($port));
        } finally {
            $port->close();
        }
    }
}
