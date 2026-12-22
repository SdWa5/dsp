<?php

namespace App\Tests\Tuning\Report\Hall;

use App\Tuning\Report\Hall\HallTakes;
use PHPUnit\Framework\TestCase;

final class HallTakesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sdwa5-dsp-hall-takes-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    public function testReadsMeasureTakesInTakeOrderAndSkipsEverythingElse(): void
    {
        $this->take('tec-1-hf-probe-2', '2026-12-17T12:41:51+00:00');
        $this->take('tec-1-hf-probe', '2026-12-17T12:32:27+00:00', gains: ['Out5' => ['from' => 0, 'to' => -30]]);
        file_put_contents($this->dir.'/dcx-links.json', json_encode(['state' => []], \JSON_THROW_ON_ERROR));
        file_put_contents($this->dir.'/home-take.json', json_encode(['shots' => [], 'channels' => []], \JSON_THROW_ON_ERROR));

        $takes = new HallTakes([$this->dir]);

        self::assertSame(['tec-1-hf-probe', 'tec-1-hf-probe-2'], array_keys($takes->takes));
        self::assertSame(['tec-1-hf-probe-2'], $takes->named('/-\d+$/'));
        self::assertSame(-30.0, $takes->trim('tec-1-hf-probe'));
        self::assertNull($takes->trim('tec-1-hf-probe-2'));
        self::assertSame(-40.0, $takes->levels('tec-1-hf-probe', 1)['rms'] ?? null);
        self::assertSame([['hz' => 100.0, 'label' => '100Hz', 'db' => -50.0]], $takes->bands('tec-1-hf-probe', 1));
        self::assertSame(0.9, $takes->transfer('tec-1-hf-probe', 1)['bands'][0]['coherence'] ?? null);
        self::assertNull($takes->transfer('tec-1-hf-probe', 6));
        self::assertTrue(HallTakes::holds($this->dir));
    }

    public function testSpotsFollowWhereTheMicsStood(): void
    {
        $this->take('skram-1', '2026-12-16T23:44:00+00:00');
        $this->take('match-r1', '2026-12-18T04:59:00+00:00');
        $this->take('silence-before-stack-stands', '2026-12-18T06:44:00+00:00');
        $this->take('tops-again-r1', '2026-12-18T07:27:00+00:00', calibration: 'files/calibration/match-r1-in2.txt');

        $takes = new HallTakes([$this->dir]);

        self::assertSame([1 => 'F1 (M1)', 2 => 'F2 (M2)', 3 => 'F3 (M3)'], $takes->spots(['skram-1']));
        self::assertSame([1 => 'Take 0 (M1)', 2 => 'Take 0 (M2)', 3 => 'Take 0 (M3)'], $takes->spots(['match-r1']));
        self::assertSame([1 => 'P1 (M1)', 2 => 'P3 (M2)', 3 => 'P2 (M3)'], $takes->spots(['tops-again-r1', 'silence-before-stack-stands']));
        // no spot fits a section whose takes stood in different places
        self::assertSame([1 => 'M1', 2 => 'M2', 3 => 'M3'], $takes->spots(['skram-1', 'tops-again-r1']));
        self::assertSame('stands', $takes->place('tops-again-r1'));
    }

    public function testLogRowsFindATakeAlsoByItsFormerName(): void
    {
        $this->take('flexy-10', '2026-12-17T01:01:52+00:00');
        file_put_contents($this->dir.'/context.md', implode("\n", [
            '# Context',
            '',
            '| Time | Step | Note |',
            '|---|---|---|',
            '| 02:01 | 3.5 | `flexy-1` through OUT4 |',
            '| 02:14 | 3.5 | `flexy-2` and `flexy-10x` elsewhere |',
            '| 13:45 | 3.5 | Renamed: `flexy-1` → `flexy-10`, `flexy-2` → `flexy-5` |',
        ]));

        $takes = new HallTakes([$this->dir]);

        self::assertSame(['flexy-1' => 'flexy-10', 'flexy-2' => 'flexy-5'], $takes->renamed);
        self::assertSame(['02:01: flexy-1 through OUT4', '13:45: Renamed: flexy-1 → flexy-10, flexy-2 → flexy-5'], $takes->logFor(['flexy-10']));
    }

    public function testFanSpeedsComeFromTheContextFileAndAreHeldAgainstTheSilenceTakes(): void
    {
        $this->take('silence-before-tec-1', '2026-12-17T12:00:00+00:00');
        $this->take('tec-1', '2026-12-17T12:05:00+00:00');
        $this->take('tec-2', '2026-12-17T12:10:00+00:00');
        $this->take('tec-3', '2026-12-17T12:15:00+00:00');
        $this->context('silence-before-tec-1', [[3100, 3200], [3300, 4100]]);
        $this->context('tec-1', [[3500, 3600]]);
        $this->context('tec-2', [[5900, 6000], [7000, 6900]]);

        $takes = new HallTakes([$this->dir]);

        self::assertSame(['fan1_rpm' => [5900.0, 7000.0], 'fan2_rpm' => [6000.0, 6900.0]], $takes->fans['tec-2']);
        self::assertArrayNotHasKey('tec-3', $takes->fans);
        self::assertSame(4100.0, $takes->quietFans());
        self::assertSame(['tec-2'], $takes->loud(['tec-1', 'tec-2', 'tec-3']));
        self::assertSame('fan1 5900–7000, fan2 6000–6900 rpm', $takes->fanText('tec-2'));
        self::assertSame('fan1 3500, fan2 3600 rpm', $takes->fanText('tec-1'));
        self::assertNull($takes->fanText('tec-3'));
    }

    public function testWithoutSilenceContextNoTakeIsLoud(): void
    {
        $this->take('tec-1', '2026-12-17T12:05:00+00:00');
        $this->context('tec-1', [[7000, 7000]]);

        $takes = new HallTakes([$this->dir]);

        self::assertNull($takes->quietFans());
        self::assertSame([], $takes->loud(['tec-1']));
    }

    public function testDirectoryWithoutMeasureTakesFails(): void
    {
        file_put_contents($this->dir.'/dcx-links.json', '{}');

        self::assertFalse(HallTakes::holds($this->dir));
        $this->expectExceptionMessage('No measure take JSON in '.$this->dir);
        new HallTakes([$this->dir]);
    }

    /**
     * Writes <name>.context.json as `tune context` does, one thermal sample per [fan1, fan2] pair.
     *
     * @param list<array{int, int}> $samples
     */
    private function context(string $name, array $samples): void
    {
        $thermal = array_map(static fn (array $rpm): array => ['fan1_rpm' => $rpm[0], 'fan2_rpm' => $rpm[1], 'pkg_c' => 50], $samples);
        file_put_contents($this->dir.'/'.$name.'.context.json', json_encode(['thermal' => $thermal], \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, array{from: float|int, to: float|int}> $gains
     */
    private function take(string $name, string $time, array $gains = [], ?string $calibration = null): void
    {
        $channel = [
            'levels' => ['rms' => -40.0, 'peak' => -30.0, 'crest' => 10.0, 'clipped' => 0],
            'bands' => [['hz' => 100.0, 'label' => '100Hz', 'db' => -50.0]],
            'transfer' => ['bands' => [['hz' => 100.0, 'label' => '100Hz', 'db' => -3.0, 'phase' => 10.0, 'coherence' => 0.9]]],
        ];
        $take = ['time' => $time, 'gains' => $gains, 'channels' => ['1' => $channel, '2' => ['calibration' => $calibration] + $channel, '6' => ['transfer' => null] + $channel]];
        file_put_contents($this->dir.'/'.$name.'.json', json_encode($take, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
    }
}
