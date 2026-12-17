<?php

namespace App\Measurement;

/**
 * Keeps recordings that a retry would overwrite or a session drops, since measurement data is never deleted.
 */
final class TakeFile
{
    /**
     * Renames the file, when there is one, to the first free name of the form take-1.$mark-1.wav, such as
     * take-1.failed-1.wav, and returns it.
     */
    public static function setAside(string $path, string $mark): ?string
    {
        if (!file_exists($path)) {
            return null;
        }
        $extension = '.'.pathinfo($path, \PATHINFO_EXTENSION);
        $base = substr($path, 0, -\strlen($extension));
        $n = 1;
        while (file_exists($kept = \sprintf('%s.%s-%d%s', $base, $mark, $n, $extension))) {
            ++$n;
        }
        if (!@rename($path, $kept)) {
            throw new \RuntimeException(\sprintf('Cannot rename %s to keep it, so nothing overwrites it.', $path));
        }

        return $kept;
    }
}
