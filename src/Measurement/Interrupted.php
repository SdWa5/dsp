<?php

namespace App\Measurement;

/**
 * A measurement stopped by Ctrl+C, by SIGTERM or by switching its test tone off.
 */
final class Interrupted extends \RuntimeException
{
}
