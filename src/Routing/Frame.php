<?php

namespace App\Routing;

/**
 * A frame around the boxes of one device or one system. Collapsed, it becomes a single box in its own column, or an
 * empty frame across all columns of its boxes when they stand in several.
 */
final readonly class Frame
{
    public const DEVICE = 'device';
    public const SYSTEM = 'system';

    /**
     * @param string      $label  frame title; italic for a device, bold for a system
     * @param string|null $parent id of the frame around this one, null at the top
     * @param string      $column column of the box that replaces the frame when it is collapsed
     * @param string      $style  self::DEVICE or self::SYSTEM
     * @param string      $color  border color
     */
    public function __construct(
        public string $id,
        public string $label,
        public ?string $parent,
        public string $column,
        public string $style = self::DEVICE,
        public string $color = '#888888',
    ) {
    }
}
