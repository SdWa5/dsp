<?php

namespace App\Tests\Tuning;

use App\Filter\Chain;
use PHPUnit\Framework\TestCase;

/**
 * Acceptance of the laptop rig on the home Bose 301 rig (home session A): drift, linearity, noise floor,
 * repeatability and a planted 6 dB cut, over the takes in tests/fixtures/home-bose/.
 *
 * The takes of 2026-12-08 used the headset mic, which hears only ca. 1 to 8 kHz, so every band check covers that
 * range (option B of the plan); the measurement mic repeats them over 200 Hz to 5 kHz.
 */
final class HomeBoseTest extends TestCase
{
    private const DIR = __DIR__.'/../fixtures/home-bose/';
    private const FROM_HZ = 1000.0;
    private const TO_HZ = 8000.0;

    public function testA1aDelayDoesNotDrift(): void
    {
        $shots = self::take('a1-drift')['shots'];

        $drift = $shots[4]['transfer']['delay'] - $shots[0]['transfer']['delay'];

        self::assertEqualsWithDelta(0.0, $drift, 0.05, 'delay of shot 5 − shot 1 in samples');
    }

    /**
     * |H| only: the broadband RMS of a headset take is the room noise below 1 kHz (the floor take reads −48.9 dBFS
     * against −50 dBFS with noise), so it cannot show the 6 dB step.
     */
    public function testA1bCaptureIsLinear(): void
    {
        $quiet = self::take('a1-level26')['shots'];
        $full = self::take('a2-full-1')['shots'];

        foreach ([0, 1] as $shot) {
            $quietBands = self::bands($quiet[$shot]);
            foreach (self::bands($full[$shot]) as $label => $db) {
                self::assertEqualsWithDelta($db, $quietBands[$label], 0.3, "|H| of shot $shot at $label");
            }
        }
    }

    public function testA1cNoiseFloorIsLowEnough(): void
    {
        $floor = self::bands(self::take('a1-floor')['shots'][0]);

        foreach (self::bands(self::take('a2-full-1')['shots'][0]) as $label => $db) {
            self::assertGreaterThanOrEqual(12.0, $db - $floor[$label], "gap at $label");
        }
    }

    public function testA2TakesRepeat(): void
    {
        $takes = array_map(static fn (int $index): array => self::take("a2-full-$index"), range(1, 5));

        foreach ([0, 1] as $shot) {
            $bands = array_map(static fn (array $take): array => self::bands($take['shots'][$shot]), $takes);
            foreach (array_keys($bands[0]) as $label) {
                $values = array_column($bands, $label);
                self::assertLessThanOrEqual(0.5, self::spread($values), "spread of shot $shot at $label");
            }
        }

        $delays = array_map(static fn (array $take): float => $take['shots'][1]['transfer']['delay'] - $take['shots'][0]['transfer']['delay'], $takes);
        self::assertLessThanOrEqual(0.5, max($delays) - min($delays), 'spread of out2 − out1 in samples');
    }

    /**
     * Third-octave bands instead of points with γ² ≥ 0.9: the headset mic tops out at γ² 0.89, which leaves two
     * such points. Magnitude only, because two laptop takes differ in start offset.
     */
    public function testA3CutMatchesThePrediction(): void
    {
        $cutTake = self::take('a3-cut');
        $baseTake = self::take('a2-full-1');
        $predictedCut = Chain::output($cutTake['settings']['out1']);
        $predictedBase = Chain::output($baseTake['settings']['out1']);

        $base = self::bands($baseTake['shots'][0]);
        $hz = array_column($cutTake['shots'][0]['transfer']['bands'], 'hz', 'label');

        $cut = self::bands($cutTake['shots'][0]);
        self::assertCount(10, $cut);
        foreach ($cut as $label => $db) {
            $predicted = $predictedCut->db($hz[$label]) - $predictedBase->db($hz[$label]);
            self::assertEqualsWithDelta($predicted, $db - $base[$label], 1.0, "cut at $label");
        }
        self::assertEqualsWithDelta(-6.0, $predictedCut->db($hz['2.5kHz']) - $predictedBase->db($hz['2.5kHz']), 0.05);
    }

    /**
     * @param list<float> $values
     */
    private static function spread(array $values): float
    {
        if ([] === $values) {
            return \INF;
        }

        return max($values) - min($values);
    }

    /**
     * @return array<string, mixed>
     */
    private static function take(string $name): array
    {
        $json = file_get_contents(self::DIR.$name.'.json');
        self::assertIsString($json, "fixture $name");

        return json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * Third-octave |H| in dB from FROM_HZ to TO_HZ, by band label.
     *
     * @param array<string, mixed> $shot
     *
     * @return array<string, float>
     */
    private static function bands(array $shot): array
    {
        $bands = [];
        foreach ($shot['transfer']['bands'] as $band) {
            if ($band['hz'] >= self::FROM_HZ * 0.99 && $band['hz'] <= self::TO_HZ * 1.01) {
                $bands[$band['label']] = (float) $band['db'];
            }
        }

        return $bands;
    }
}
