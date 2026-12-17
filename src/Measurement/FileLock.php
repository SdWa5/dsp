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
     * @return resource
     */
    public static function acquire(string $path, string $busy)
    {
        // Read access is enough for a lock file that another user created
        $lock = @fopen($path, 'c') ?: @fopen($path, 'r');
        if (false === $lock) {
            throw new BridgeException(\sprintf('Cannot open the lock %s.', $path), 503);
        }
        if (!flock($lock, \LOCK_EX | \LOCK_NB)) {
            fclose($lock);

            throw new BridgeException($busy, 409);
        }

        return $lock;
    }
}
