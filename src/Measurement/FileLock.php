<?php

namespace App\Measurement;

use App\Bridge\BridgeException;

/**
 * An exclusive lock on a file, shared by the console and PHP-FPM.
 */
final class FileLock
{
    /**
     * Takes the lock at once or throws a BridgeException, code 409 with $busy when it is held and code 503 when the
     * file cannot be opened. The lock lasts until the returned handle is closed or goes out of scope.
     *
     * The file opens close-on-exec: a flock lasts while any process holds the descriptor, so a process started
     * under the lock, such as the analyzer worker a take starts, would otherwise hold it after the step ends.
     *
     * @return resource
     */
    public static function acquire(string $path, string $busy)
    {
        // Read access is enough for a lock file that another user created
        $lock = @fopen($path, 'ce') ?: @fopen($path, 're');
        if (false === $lock) {
            throw new BridgeException(\sprintf('Cannot open the lock %s.', $path), 503);
        }
        if (!flock($lock, \LOCK_EX | \LOCK_NB)) {
            fclose($lock);

            throw new BridgeException($busy, 409);
        }

        return $lock;
    }

    /**
     * Whether a process holds the lock, read from /proc/locks, so that the question never blocks the lock itself.
     * False where /proc/locks is not readable.
     */
    public static function held(string $path): bool
    {
        $locks = @file_get_contents('/proc/locks');
        $stat = @stat($path);
        if (false === $locks || false === $stat) {
            return false;
        }
        $dev = $stat['dev'];

        return str_contains($locks, \sprintf(' %02x:%02x:%d ', ($dev >> 8) & 0xFFF, ($dev & 0xFF) | (($dev >> 12) & 0xFFF00), $stat['ino']));
    }
}
