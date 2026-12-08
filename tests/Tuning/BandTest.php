<?php

namespace App\Tests\Tuning;

use App\Tuning\Band;
use Maantje\Charts\Chart;
use Maantje\Charts\XAxis;
use Maantje\Charts\YAxis;
use PHPUnit\Framework\TestCase;

final class BandTest extends TestCase
{
    public function testDrawsAFilledAreaAndBothEdges(): void
    {
        $band = new Band([[0.0, -1.0, 1.0], [1.0, -2.0, 0.5], [2.0, 0.0, 3.0]], '#2a78b84d', '#2a78b8');
        $svg = (new Chart(
            width: 400,
            height: 200,
            yAxis: new YAxis(minValue: -3.0, maxValue: 3.0),
            xAxis: new XAxis(data: [0.0, 1.0, 2.0], minValue: 0.0, maxValue: 2.0),
            series: [$band],
        ))->render();

        self::assertSame(-2.0, $band->minValue());
        self::assertSame(3.0, $band->maxValue());
        self::assertSame(1, substr_count($svg, 'fill="#2a78b84d"'));
        self::assertSame(2, substr_count($svg, 'stroke="#2a78b8"'));
        self::assertMatchesRegularExpression('/d="M[^"]+ Z"/', $svg);
    }

    public function testFewerThanTwoPointsDrawNothing(): void
    {
        $chart = new Chart(width: 100, height: 100, yAxis: new YAxis(minValue: 0.0, maxValue: 1.0), xAxis: new XAxis(data: [0.0], minValue: 0.0, maxValue: 1.0));

        self::assertSame('', (new Band([[0.5, 0.0, 1.0]], '#0000001a', '#000000'))->render($chart));
    }
}
