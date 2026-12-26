<?php

declare(strict_types=1);

namespace App\Tests\Docs;

use App\Docs\FieldCurves;
use App\Docs\MeasurementCharts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MeasurementChartsTest extends TestCase
{
    private const HEADINGS = [
        'output-gain-at-compressor-ratio-110',
        'b5-output-ceiling',
        'b6-the-image-of-a-working-compressor',
        'b6-the-image-of-a-working-compressor',
        'limiter-onset',
        's2-subs',
        's2-tecnare-l',
        'gain-rider',
        'measurement-conditions-and-results',
        'top-delay-at-three-mic-positions',
        'notebook-fan-noise-at-the-headset-2026-12-11',
    ];

    /**
     * The values are the model columns of docs/measurements.md.
     */
    public function testLawOfADoubledGain(): void
    {
        foreach ([12 => 21.3, 9 => 15.5, 6 => 10.0, 0 => 0.0, -6 => -8.0, -20 => -23.0, -40 => -43.0] as $gain => $level) {
            self::assertEqualsWithDelta($level, MeasurementCharts::levelOfDoubledGain($gain), .05, "$gain dB");
        }
        foreach ([1 => [1.5, 24.8], 3 => [4.2, 15.3], 6 => [8.0, 9.6], 10 => [12.6, 5.7]] as $reduction => [$drop, $image]) {
            self::assertEqualsWithDelta(-$drop, MeasurementCharts::levelOfDoubledGain(-$reduction), .05, "$reduction dB");
            self::assertEqualsWithDelta(-$image, MeasurementCharts::imageOfDoubledGain(-$reduction), .05, "$reduction dB");
        }
    }

    public function testEveryGraphStandsRightBeforeItsTable(): void
    {
        $page = self::page();
        $html = MeasurementCharts::insert($page);

        self::assertSame(\count(self::HEADINGS), preg_match_all('~<figure>.*?</figure>\n(?=<table>)~s', $html));
        self::assertSame($page, preg_replace('~<figure>.*?</figure>\n~s', '', $html));
        self::assertSame(11, substr_count($html, '<figcaption>'));

        $graphs = explode('<h2 ', $html);
        self::assertSame([0, 1, 1, 2, 1, 1, 1, 1, 1, 1, 1], array_map(static fn (string $part): int => substr_count($part, '<figure>'), $graphs));
    }

    public function testNamesAndValuesComeFromTheTable(): void
    {
        preg_match('~id="s2-subs".*?(?=<table>)~s', MeasurementCharts::insert(self::page()), $match);
        $graph = $match[0] ?? '';

        self::assertSame(3, preg_match_all('~<li><span class="sw line" style="--c:#[0-9a-f]{6}"></span>([^<]+)</li>~', $graph, $names));
        self::assertSame(['Sub one', 'Sub &amp; two', 'Sub three'], $names[1]);
        self::assertSame(9, substr_count($graph, '<circle'), 'one dot per value');

        // 20 Hz to 2.5 kHz span the plot, so 1.6 kHz lies at 91 % and not at the left edge as 1.6 Hz would.
        preg_match_all('~<circle\s[^>]*?cx="([\d.]+)"~', $graph, $dots);
        $x = array_map(floatval(...), $dots[1]);
        self::assertEqualsWithDelta(log(1600 / 20) / log(2500 / 20), ($x[1] - $x[0]) / ($x[2] - $x[0]), .001);
    }

    public function testAFieldTakeIsDrawnFromItsPointsUnderTheNameInTheTable(): void
    {
        preg_match('~id="measurement-conditions-and-results".*?(?=<table>)~s', MeasurementCharts::insert(self::page()), $match);
        $graph = $match[0] ?? '';

        preg_match_all('~</span>([^<]+)</li>~', $graph, $names);
        self::assertSame(['Low', 'All'], $names[1]);
        self::assertSame(\count(FieldCurves::LEVELS[36]) + \count(FieldCurves::LEVELS[46]), substr_count($graph, '<circle'));
    }

    #[DataProvider('pagesThatDoNotFit')]
    public function testAPageThatDoesNotFitFails(string $old, string $new, string $message): void
    {
        $page = str_replace($old, $new, self::page(), $count);
        self::assertSame(1, $count);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);
        MeasurementCharts::insert($page);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function pagesThatDoNotFit(): iterable
    {
        yield 'a renamed heading' => ['id="limiter-onset"', 'id="onset-of-the-limiter"', 'The page has no heading "limiter-onset".'];
        yield 'a removed table' => [self::table([['Band', 'A', 'B'], ['4 to 8 kHz', '+0.1 dB', '+0.4 dB']]), '', 'There is no table 3 below "b6-the-image-of-a-working-compressor".'];
        yield 'a value without a number' => ['<td>-0.53 dB</td>', '<td>not measured</td>', 'There is no number in "not measured".'];
        yield 'a take without a curve' => ['<td>46</td>', '<td>41</td>', 'There is no curve of take 41.'];
        yield 'a time without its end' => ['<td>0 to 60 s</td>', '<td>60 s</td>', '"60 s" is no span.'];
    }

    /**
     * A page with the headings and tables that MeasurementCharts reads, with invented values.
     */
    private static function page(): string
    {
        $tables = [
            [[['Set', 'At 1:1.0', 'Model', 'Exact'], ['+6 dB', '+9.7 dB', '+10.0 dB', '+6.0 dB'], ['-6 dB', '-8.2 dB', '-8.0 dB', '']]],
            [[['Gains', 'A', 'B', 'Peak', 'Crest'], ['0 dB', 'x', 'y', '-20.0 dBFS', '12.0 dB'], ['+6 dB', 'x', 'y', '-10.0 dBFS', '10.0 dB']]],
            [
                [['Run', 'Signal', 'Compressor', 'Depth', 'Image', 'Model'], ['a', '5 kHz', 'Limit', '4.89 dB', '-14.4 dB', '-14.1 dB'], ['b', '5 kHz', 'Limit', '8.57 dB', '-9.4 dB', '-9.0 dB']],
                [['Gain reduction', 'RMS drop'], ['1 dB', '1.5 dB']],
                [['Band', 'A', 'B'], ['4 to 8 kHz', '+0.1 dB', '+0.4 dB']],
            ],
            [[['Threshold', '100 Hz', '1 kHz', '5 kHz'], ['-22 dB', '-0.06 dB', '-0.10 dB', '-0.11 dB'], ['-24 dB', '-0.07 dB', '-0.53 dB', '-0.55 dB']]],
            [[['Band', 'Sub one', 'Sub & two', 'Sub three'], ['20 Hz', '-20', '-24', '-26'], ['1.6 kHz', '+1', '0', '−2'], ['2.5 kHz', '-3', '-2', '-4']]],
            [[['Band', 'Woofer', 'Horn', 'Both'], ['200 Hz', '-50', '', '-50'], ['2 kHz', '-60', '-58', '-57'], ['10 kHz', '', '-52', '-52']]],
            [[['Time', 'Step', 'Rider gain', 'Average', 'Status'], ['0 to 60 s', 'start', '-6.0 dB', '-17.0 dB', 'steady after 20 s'], ['60 to 90 s', 'silence', '-6.0 dB', '', 'silent']]],
            [[['Playing', 'Take'], ['Low', '36'], ['All', '46']]],
            [[['Mic', 'Without', 'With'], ['A', '42', '43'], ['B', '48', '47']]],
            [[['Duty', 'RPM', '125 Hz', '1 kHz'], ['100 %', '7000', '24.0', '35.0'], ['40 %', '3000', '19.0', '21.0']]],
        ];
        $page = "<h1>Page</h1>\n";
        foreach (array_values(array_unique(self::HEADINGS)) as $i => $heading) {
            $page .= \sprintf("<h2 id=\"%s\">Heading</h2>\n<p>Text.</p>\n%s", $heading, implode("<p>More.</p>\n", array_map(self::table(...), $tables[$i])));
        }

        return $page;
    }

    /**
     * @param list<list<string>> $rows
     */
    private static function table(array $rows): string
    {
        $html = '';
        foreach ($rows as $i => $row) {
            $tag = 0 === $i ? 'th' : 'td';
            $html .= '<tr>'.implode('', array_map(static fn (string $cell): string => "<$tag>".htmlspecialchars($cell)."</$tag>", $row))."</tr>\n";
        }

        return "<table>\n$html</table>\n";
    }
}
