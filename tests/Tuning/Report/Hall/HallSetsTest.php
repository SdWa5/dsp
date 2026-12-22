<?php

namespace App\Tests\Tuning\Report\Hall;

use App\Tuning\HallReport;
use App\Tuning\Report\Hall\HallCharts;
use App\Tuning\Report\Hall\HallTakes;
use App\Tuning\SessionCharts;
use PHPUnit\Framework\TestCase;

/**
 * Sets of repeats on the hall page: mean ± 1 SD band and zoom for a set of three takes, the single-take caption and
 * no band for a set of one.
 */
final class HallSetsTest extends TestCase
{
    /** Third-octave centres of the synthetic takes, 20 Hz to 20 kHz */
    private const HZ = [20.0, 25.1, 31.6, 39.8, 50.1, 63.1, 79.4, 100.0, 125.9, 158.5, 199.5, 251.2, 316.2, 398.1, 501.2, 631.0, 794.3, 1000.0, 1258.9, 1584.9, 1995.3, 2511.9, 3162.3, 3981.1, 5011.9, 6309.6, 7943.3, 10000.0, 12589.3, 15848.9, 19952.6];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sdwa5-dsp-hall-sets-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    public function testSetTransferIsTheMeanAndSampleDeviationOfItsTakes(): void
    {
        $this->take('skram-both-r1', '2026-12-17T22:00:00+00:00', -1.0);
        $this->take('skram-both-r2', '2026-12-17T22:01:00+00:00', 0.0);
        $this->take('skram-both-r3', '2026-12-17T22:02:00+00:00', 1.0);
        $this->take('skram-1', '2026-12-16T23:44:00+00:00', 0.0);

        $takes = new HallTakes([$this->dir]);

        self::assertSame('skram-both', HallTakes::set('skram-both-r3'));
        self::assertSame('skram-1', HallTakes::set('skram-1'));
        self::assertSame(['skram-1' => ['skram-1'], 'skram-both' => ['skram-both-r1', 'skram-both-r2', 'skram-both-r3']], $takes->sets());
        self::assertSame(['skram-both' => ['skram-both-r1', 'skram-both-r2', 'skram-both-r3']], $takes->sets('/-both$/'));

        $bands = $takes->setTransfer(['skram-both-r1', 'skram-both-r2', 'skram-both-r3'], 1);
        self::assertCount(\count(self::HZ), $bands);
        self::assertEqualsWithDelta(-10.0, $bands[7]['db'], 1e-9);
        self::assertEqualsWithDelta(1.0, $bands[7]['sd'], 1e-9);
        self::assertSame(3, $bands[7]['n']);
        self::assertEqualsWithDelta(0.9, $bands[7]['coherence'], 1e-9);
        self::assertEqualsWithDelta([log10(100.0), -11.0, -9.0], HallCharts::sdBand($bands)[7] ?? [], 1e-9);
        self::assertNull(HallCharts::sdBand($takes->setTransfer(['skram-1'], 1)));
    }

    public function testRangesFollowTheSetName(): void
    {
        self::assertSame(HallCharts::SUB_BAND, HallCharts::range('flexy-both-floor-base'));
        self::assertSame(HallCharts::TOP_CROSSOVER, HallCharts::range('tops-floor'));
        self::assertSame(HallCharts::TOP_CROSSOVER, HallCharts::range('tec-1-hf'));
        self::assertSame(HallCharts::SUB_CROSSOVER, HallCharts::range('stack-raw'));
        self::assertSame(HallCharts::SUB_CROSSOVER, HallCharts::range('match'));
        self::assertNull(HallCharts::range('b1-out1-vs-out7'));
    }

    public function testThreeRepeatsDrawABandAndAZoomAndASingleTakeKeepsItsCaption(): void
    {
        foreach ([1, 2, 3] as $i) {
            $this->take('skram-both-floor-base-r'.$i, \sprintf('2026-12-17T22:0%d:00+00:00', $i), $i - 2.0);
        }
        foreach ([1, 2, 3] as $i) {
            $this->take('skram-both-floor-r'.$i, \sprintf('2026-12-17T22:1%d:00+00:00', $i), 0.5 * ($i - 2));
        }
        $this->take('skram-1', '2026-12-16T23:44:00+00:00', 0.0);

        $sections = array_column((new HallReport([$this->dir]))->sections(), null, 'id');

        // the base set beside its show set, in one section with three panels
        self::assertArrayHasKey('set-skram-both-floor', $sections);
        self::assertArrayNotHasKey('other', $sections);
        $set = $sections['set-skram-both-floor'];
        self::assertSame('Both SKRAM, floor spots: base and show (skram-both-floor)', $set['title']);
        self::assertSame(['skram-both-floor-base, mean of 3 takes', 'skram-both-floor, mean of 3 takes'], \array_slice(array_column($set['legend'], 'label'), 0, 2));
        self::assertStringNotContainsString('Single takes', $set['read']);
        self::assertArrayHasKey('panels', $set);
        self::assertSame(['F1 (M1)', 'F2 (M2)', 'F3 (M3)'], array_column($set['panels'], 'title'));
        $svg = $set['panels'][0]['svg'];
        // ±1 SD band of each set inside the sub band, and two dashed zoom lines
        self::assertStringContainsString('fill="'.HallCharts::color(0).SessionCharts::BAND_FILL.'"', $svg);
        self::assertStringContainsString('fill="'.HallCharts::color(1).SessionCharts::BAND_FILL.'"', $svg);
        self::assertSame(2, substr_count($svg, 'stroke-dasharray="4 4"'));
        self::assertSame(1, substr_count($svg, '<svg'));
        self::assertStringContainsString('±1 SD band of a set\'s takes', implode(' ', array_column($set['legend'], 'label')));

        // one take: its line, the caption, no band, but the zoom of the sub band
        $single = $sections['skram'];
        self::assertStringEndsWith('Single takes, no scatter band.', $single['read']);
        self::assertArrayHasKey('panels', $single);
        $svg = $single['panels'][0]['svg'];
        self::assertStringNotContainsString(SessionCharts::BAND_FILL.'"', $svg);
        self::assertSame(2, substr_count($svg, 'stroke-dasharray="4 4"'));
    }

    public function testASectionMixingRepeatsAndSingleTakesSaysWhichLinesHaveNoBand(): void
    {
        foreach ([1, 2, 3] as $i) {
            $this->take('skram-3-r'.$i, \sprintf('2026-12-17T22:0%d:00+00:00', $i), $i - 2.0);
        }
        $this->take('skram-1', '2026-12-16T23:44:00+00:00', 0.0);

        $sections = array_column((new HallReport([$this->dir]))->sections(), null, 'id');

        self::assertStringEndsWith('Lines without a band are single takes.', $sections['skram']['read']);
        self::assertSame(['skram-1', 'skram-3-r1', 'skram-3-r2', 'skram-3-r3'], $sections['skram']['takes'] ?? []);
    }

    /**
     * A measure take with mics 1 to 3 and the reference 6: transfer -10 dB + $offset in every band, γ² 0.9.
     */
    private function take(string $name, string $time, float $offset): void
    {
        $transfer = array_map(static fn (float $hz): array => ['hz' => $hz, 'label' => $hz.'Hz', 'db' => -10.0 + $offset, 'phase' => 0.0, 'coherence' => 0.9], self::HZ);
        $channel = [
            'levels' => ['rms' => -40.0, 'peak' => -30.0, 'crest' => 10.0, 'clipped' => 0],
            'bands' => array_map(static fn (float $hz): array => ['hz' => $hz, 'label' => $hz.'Hz', 'db' => -50.0], self::HZ),
            'transfer' => ['bands' => $transfer, 'delay_ms' => 20.0],
        ];
        $take = [
            'time' => $time,
            'signal' => 'Pink Noise',
            'seconds' => 60,
            'settle' => 2,
            'played' => ['Out3'],
            'gains' => ['Out3' => ['from' => 0, 'to' => -20]],
            'channels' => ['1' => $channel, '2' => $channel, '3' => $channel, '6' => ['transfer' => null] + $channel],
        ];
        file_put_contents($this->dir.'/'.$name.'.json', json_encode($take, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
    }
}
