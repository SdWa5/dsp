<?php

namespace App\Dcx;

/**
 * A byte stream to the DCX2496's RS-232 port. TtyPort is the real one, tests use a scripted fake.
 */
interface SerialPort
{
    public function write(string $bytes): void;

    /**
     * Returns the bytes that arrive within $timeout seconds, '' when none do. Returns as soon as some arrived.
     *
     * @phpstan-impure
     */
    public function read(float $timeout): string;

    public function close(): void;

    /**
     * Short description for logs and the UI, e.g. "/dev/ttyUSB0".
     */
    public function describe(): string;
}
