<?php

namespace App\Dcx;

use Symfony\Component\Process\Process;

/**
 * A serial tty such as a USB-to-RS-232 adapter's /dev/ttyUSB0, set to 38400 baud 8N1 without flow control as the
 * field session used (docs/measurements.md "DCX2496 serial control"). stty sets the line, so no termios code is
 * needed. An exclusive lock on a file per device keeps the editor and the CLI from talking to the DCX2496 at the
 * same time; the second one waits up to $lockTimeout seconds.
 */
final class TtyPort implements SerialPort
{
    public const BAUD = 38400;

    /** Seconds a write may wait for the line to take more bytes; 1 kB takes ca. 0.27 s at 38400 baud */
    public const WRITE_TIMEOUT = 2.0;

    /** @var resource|null */
    private $stream;
    /** @var resource|null */
    private $lock;

    public function __construct(
        private readonly string $device,
        private readonly string $lockDirectory,
        private readonly float $lockTimeout = 10.0,
    ) {
    }

    public function write(string $bytes): void
    {
        $stream = $this->open();
        $written = 0;
        $deadline = microtime(true) + self::WRITE_TIMEOUT;
        while ($written < \strlen($bytes)) {
            $n = @fwrite($stream, substr($bytes, $written));
            if (false === $n) {
                throw new DcxException(\sprintf('Cannot write to %s. Was the adapter unplugged?', $this->device));
            }
            $written += $n;
            if (0 === $n) {
                // The non-blocking line is full: wait until it takes more, but not forever
                $left = $deadline - microtime(true);
                $read = $except = null;
                $write = [$stream];
                if ($left <= 0 || false === @stream_select($read, $write, $except, (int) $left, (int) (($left - (int) $left) * 1e6))) {
                    throw new DcxException(\sprintf('%s took %d of %d bytes within %s s.', $this->device, $written, \strlen($bytes), self::WRITE_TIMEOUT));
                }
            }
        }
        fflush($stream);
    }

    public function read(float $timeout): string
    {
        $stream = $this->open();
        $read = [$stream];
        $write = $except = null;
        $timeout = max(0.0, $timeout);
        $ready = @stream_select($read, $write, $except, (int) $timeout, (int) (($timeout - (int) $timeout) * 1e6));
        if (false === $ready) {
            throw new DcxException(\sprintf('Cannot read from %s.', $this->device));
        }
        if (0 === $ready) {
            return '';
        }
        $chunk = fread($stream, 4096);
        // Readable but nothing to read is the end of the stream: the adapter is gone
        if (false === $chunk || ('' === $chunk && feof($stream))) {
            throw new DcxException(\sprintf('%s closed. Was the adapter unplugged?', $this->device));
        }

        return $chunk;
    }

    public function close(): void
    {
        if (null !== $this->stream) {
            fclose($this->stream);
            $this->stream = null;
        }
        if (null !== $this->lock) {
            flock($this->lock, \LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }

    public function describe(): string
    {
        return $this->device;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * The adapter the editor and the CLI use when none is named: $SDWA5_DSP_DCX_PORT, else /dev/ttyUSB0.
     */
    public static function configured(): string
    {
        return getenv('SDWA5_DSP_DCX_PORT') ?: '/dev/ttyUSB0';
    }

    /**
     * Where the lock files go: /run/lock, which every user may write on Debian, else the temp directory.
     */
    public static function lockDirectory(): string
    {
        return is_dir('/run/lock') && is_writable('/run/lock') ? '/run/lock' : sys_get_temp_dir();
    }

    /**
     * The lock file name of a device: by the resolved path, so /dev/serial/by-id/… and the /dev/ttyUSB0 it links to
     * share one lock.
     */
    public static function lockName(string $device): string
    {
        return 'dcx-'.preg_replace('/[^A-Za-z0-9_.-]/', '_', basename(realpath($device) ?: $device)).'.lock';
    }

    /**
     * The stty arguments for the line, without the device.
     *
     * @return list<string>
     */
    public static function sttyArguments(): array
    {
        return [(string) self::BAUD, 'cs8', '-cstopb', '-parenb', '-crtscts', '-ixon', '-ixoff', 'raw', '-echo', 'clocal', '-hupcl'];
    }

    /**
     * @return resource
     */
    private function open()
    {
        if (null !== $this->stream) {
            return $this->stream;
        }
        $this->acquireLock();
        $stty = new Process(['stty', '-F', $this->device, ...self::sttyArguments()]);
        $stty->run();
        if (!$stty->isSuccessful()) {
            $this->close();

            throw new DcxException(\sprintf('Cannot set up %s: %s', $this->device, trim($stty->getErrorOutput()) ?: 'stty failed'));
        }
        // Close-on-exec, so no process started meanwhile keeps the port open
        $stream = @fopen($this->device, 'r+be');
        if (false === $stream) {
            $this->close();

            throw new DcxException(\sprintf('Cannot open %s. Is the adapter plugged in and the user in the dialout group?', $this->device));
        }
        stream_set_blocking($stream, false);

        return $this->stream = $stream;
    }

    private function acquireLock(): void
    {
        if (!is_dir($this->lockDirectory) && !@mkdir($this->lockDirectory, 0o775, true) && !is_dir($this->lockDirectory)) {
            throw new DcxException(\sprintf('Cannot create "%s".', $this->lockDirectory));
        }
        $file = $this->lockDirectory.'/'.self::lockName($this->device);
        // Another user's lock file opens read-only, which flock() takes as well; close-on-exec, see FileLock::acquire()
        $lock = @fopen($file, 'ce') ?: @fopen($file, 're');
        if (false === $lock) {
            throw new DcxException(\sprintf('Cannot open the lock file %s.', $file));
        }
        $deadline = microtime(true) + $this->lockTimeout;
        while (!flock($lock, \LOCK_EX | \LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lock);

                throw new DcxException(\sprintf('%s is busy: another sdwa5-dsp process holds %s.', $this->device, $file));
            }
            usleep(100_000);
        }
        $this->lock = $lock;
    }
}
