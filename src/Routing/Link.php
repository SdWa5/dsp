<?php

namespace App\Routing;

/**
 * An arrow from one box or frame to another. Audio is drawn solid, control dashed.
 */
final readonly class Link
{
    public const AUDIO = 'audio';
    public const CONTROL = 'control';

    /**
     * @param string $from  id of a box or frame
     * @param string $to    id of a box or frame
     * @param string $label text on the arrow, lines split on "\n", empty for none
     * @param string $kind  self::AUDIO or self::CONTROL
     */
    public function __construct(
        public string $from,
        public string $to,
        public string $label = '',
        public string $kind = self::AUDIO,
    ) {
    }
}
