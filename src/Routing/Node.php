<?php

namespace App\Routing;

/**
 * One device or function of a rig diagram, drawn as a box in its column.
 */
final readonly class Node
{
    /**
     * @param string      $label  text of the box, lines split on "\n"
     * @param string      $column column header the box sits under
     * @param string|null $frame  id of the innermost frame holding the box, null outside every frame
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $column,
        public ?string $frame = null,
    ) {
    }
}
