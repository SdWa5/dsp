<?php

namespace App\Tuning;

use Maantje\Charts\Chart;
use Maantje\Charts\Serie;
use Maantje\Charts\SVG\Fragment;
use Maantje\Charts\SVG\Path;

/**
 * A range band for maantje/charts: a line along the lows, a line along the highs and the area between them filled,
 * as fill_between in matplotlib. The library itself only fills a line down to the axis.
 */
final class Band extends Serie
{
    /**
     * @param list<array{float, float, float}> $points [x, low, high], ascending x
     * @param string                           $fill   area colour, #rrggbbaa for transparency
     * @param string                           $stroke colour of the low and high lines
     */
    public function __construct(
        public array $points,
        public string $fill,
        public string $stroke,
        public int $size = 1,
    ) {
        parent::__construct();
    }

    public function render(Chart $chart): string
    {
        if (\count($this->points) < 2) {
            return '';
        }
        $low = $high = [];
        foreach ($this->points as [$x, $lo, $hi]) {
            $px = $chart->xFor($x);
            $low[] = [$px, $chart->yForAxis($lo)];
            $high[] = [$px, $chart->yForAxis($hi)];
        }
        $area = self::path([...$high, ...array_reverse($low)]).' Z';

        return (string) new Fragment([
            new Path(d: $area, fill: $this->fill, stroke: 'none'),
            new Path(d: self::path($high), fill: 'none', stroke: $this->stroke, strokeWidth: $this->size),
            new Path(d: self::path($low), fill: 'none', stroke: $this->stroke, strokeWidth: $this->size),
        ]);
    }

    public function maxValue(): float
    {
        $highs = array_column($this->points, 2);

        return [] === $highs ? 0.0 : max($highs);
    }

    public function minValue(): float
    {
        $lows = array_column($this->points, 1);

        return [] === $lows ? 0.0 : min($lows);
    }

    /**
     * @param list<array{float, float}> $points pixel coordinates
     */
    private static function path(array $points): string
    {
        $parts = [];
        foreach ($points as $i => [$x, $y]) {
            $parts[] = \sprintf('%s%.2f %.2f', 0 === $i ? 'M' : 'L', $x, $y);
        }

        return implode(' ', $parts);
    }
}
