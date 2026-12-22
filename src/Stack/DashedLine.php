<?php

declare(strict_types=1);

namespace App\Stack;

use Maantje\Charts\Chart;
use Maantje\Charts\Line\Line;

/** A chart line drawn dashed, which the chart library has no option for. */
final class DashedLine extends Line
{
    public function render(Chart $chart): string
    {
        return str_replace('<path', '<path stroke-dasharray="6 4"', parent::render($chart));
    }
}
