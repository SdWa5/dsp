<?php

namespace App\Dcx;

/**
 * The DCX2496 did not answer, answered with a broken frame, or read back other values than were written.
 */
class DcxException extends \RuntimeException
{
    /** Code of an exception for a write that began and did not finish, so the device may hold a part of it */
    public const WRITE = 1;
}
