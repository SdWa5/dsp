<?php

namespace App\Dcx;

/**
 * The DCX2496 did not answer, answered with a broken frame, or read back other values than were written.
 */
class DcxException extends \RuntimeException
{
    /** Code of an exception for a value that read back differently than it was written */
    public const MISMATCH = 1;
}
