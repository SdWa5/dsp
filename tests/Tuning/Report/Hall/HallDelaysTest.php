<?php

namespace App\Tests\Tuning\Report\Hall;

use App\Tuning\Report\Hall\HallDelays;
use PHPUnit\Framework\TestCase;

/**
 * The delays JSON of tools/hall/delays.py: finding the newest file, the accessors on the committed fixture, and the
 * checks that stop a broken file before a chart draws it.
 */
final class HallDelaysTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../../../fixtures/hall-2026-12-16';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sdwa5-dsp-hall-delays-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    public function testFindsNoneInADirectoryWithout(): void
    {
        self::assertNull(HallDelays::find([$this->dir]));
    }

    public function testFindsTheNewestFile(): void
    {
        $data = $this->fixture();
        file_put_contents($this->dir.'/delays-2026-12-17.json', json_encode(['date' => '2026-12-17'] + $data, \JSON_THROW_ON_ERROR));
        file_put_contents($this->dir.'/delays-2026-12-18.json', json_encode($data, \JSON_THROW_ON_ERROR));

        $found = HallDelays::find([$this->dir]);

        self::assertNotNull($found);
        self::assertSame('2026-12-18', $found->date());
        self::assertStringEndsWith('delays-2026-12-18.json', $found->path);
    }

    public function testReadsTheCommittedFixture(): void
    {
        $delays = HallDelays::find([self::FIXTURE]);
        self::assertNotNull($delays);

        self::assertSame(['M1', 'M2', 'M3'], array_column($delays->mics(), 'name'));
        self::assertSame(48000, $delays->rate());
        $settings = $delays->settings();
        self::assertSame(['OUT3', 'OUT4', 'OUT5/OUT6'], array_column($settings, 'output'));
        self::assertSame([192, 302], [$settings[0]['delay_before'], $settings[0]['delay_after']]);
        self::assertSame(['normal', 'inverted'], [$settings[1]['polarity_before'], $settings[1]['polarity_after']]);
        self::assertSame([0, 384], [$settings[2]['delay_before'], $settings[2]['delay_after']]);

        // the numbers pair_align.py and sub_top_robust.py print for these takes
        $pair = $delays->pairLoss('M1');
        self::assertSame(['delay_ms' => -2.2, 'loss_db' => 0.8], $pair['best']['normal']);
        self::assertSame(['delay_ms' => 2.3, 'loss_db' => 0.87], $pair['best']['inverted']);
        self::assertSame(['now', 'I', 'N', 'H'], array_column($pair['marks'], 'key'));
        self::assertSame([0, 110, -106, -72], array_column($pair['marks'], 'delay_samples'));
        self::assertSame(3.57, $pair['marks'][0]['loss_db']);
        self::assertSame([-15.0, 15.0], [$pair['curves']['normal'][0][0], $pair['curves']['normal'][300][0]]);

        $mean = $delays->topLoss('mean');
        self::assertSame(['delay_ms' => 8.15, 'loss_db' => 0.45], $mean['best']['20 ms']);
        self::assertSame(['delay_ms' => 7.95, 'loss_db' => 0.76], $mean['best']['30 ms']);
        self::assertSame(['0.0' => 1.37, '8.0' => 1.38], $mean['marks']['full']);
        self::assertSame(0.22, $delays->topLoss('M2')['marks']['20 ms']['8.0']);

        $arrivals = $delays->arrivals('subs', 'M1');
        self::assertSame(HallDelays::SUB_ARRIVALS, array_keys($arrivals));
        self::assertSame([0.0, 60.0], [$arrivals['skram_before'][0][0], $arrivals['skram_before'][240][0]]);
        self::assertSame(HallDelays::TOP_ARRIVALS, array_keys($delays->arrivals('tops', 'M3')));

        $pairLevels = $delays->levels('pair', 'M1');
        self::assertSame(HallDelays::PAIR_LEVELS, array_keys($pairLevels));
        self::assertCount(8, $pairLevels['I']);
        $stack = $delays->levels('stack', 'M2');
        // the computed curve has no coherence and counts as coherent
        self::assertSame([true], array_values(array_unique(array_column($stack['before_full'], 2))));
    }

    public function testAMissingKeyStopsTheLoad(): void
    {
        $data = $this->fixture();
        unset($data['top_loss']['mics']['mean']);
        file_put_contents($this->dir.'/delays-2026-12-18.json', json_encode($data, \JSON_THROW_ON_ERROR));

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('top_loss.mics.mean is missing');
        HallDelays::find([$this->dir]);
    }

    public function testACurveThatDoesNotMatchItsAxisStopsTheLoad(): void
    {
        $data = $this->fixture();
        array_pop($data['arrivals']['subs']['M2']['flexy_after']);
        file_put_contents($this->dir.'/delays-2026-12-18.json', json_encode($data, \JSON_THROW_ON_ERROR));

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('arrivals.subs.M2.flexy_after has 240 values for 241 points');
        HallDelays::find([$this->dir]);
    }

    public function testLevelsMustMatchTheirBands(): void
    {
        $data = $this->fixture();
        array_pop($data['levels']['stack']['mics']['M3']['after_gated']['coherence']);
        file_put_contents($this->dir.'/delays-2026-12-18.json', json_encode($data, \JSON_THROW_ON_ERROR));

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('levels.stack.mics.M3.after_gated does not match its 9 bands');
        HallDelays::find([$this->dir]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        $data = json_decode((string) file_get_contents(self::FIXTURE.'/delays-2026-12-18.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
