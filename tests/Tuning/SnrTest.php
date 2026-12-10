<?php

namespace App\Tests\Tuning;

use App\Measurement\Levels;
use App\Measurement\Polarity;
use App\Tests\Support\TransferFixture;
use App\Tuning\Check;
use App\Tuning\SessionNoise;
use App\Tuning\SessionReport;
use App\Tuning\Shot;
use App\Tuning\Snr;
use App\Tuning\TakeSet;
use PHPUnit\Framework\TestCase;

final class SnrTest extends TestCase
{
    private const HZ = [125.0, 250.0, 500.0, 1000.0, 2000.0, 4000.0, 8000.0, 16000.0];

    /**
     * @param list<float> $db
     *
     * @return list<array{hz: float, db: float}>
     */
    private static function curve(array $db): array
    {
        return array_map(static fn (float $hz, float $d): array => ['hz' => $hz, 'db' => $d], self::HZ, $db);
    }

    /**
     * @return list<float>
     */
    private static function noise(int $count, float $amplitude, int $seed): array
    {
        mt_srand($seed);
        $samples = [];
        for ($i = 0; $i < $count; ++$i) {
            $samples[] = $amplitude * (mt_rand() / mt_getrandmax() * 2 - 1);
        }

        return $samples;
    }

    public function testNoiseFromTheLeadAndSnrOfAShot(): void
    {
        $lead = self::noise(24000, 0.001, 1);
        $noise = Snr::noise($lead);
        self::assertNotNull($noise);
        self::assertCount(8, $noise);
        self::assertEqualsWithDelta(1000.0, $noise[3]['hz'], 1.0);

        // 40 dB louder white noise reads ca. 40 dB SNR in every octave
        $ratio = Snr::subtract(Snr::octaves(self::noise(65536, 0.1, 2)), $noise);
        foreach ($ratio as $octave) {
            self::assertEqualsWithDelta(40.0, $octave['db'], 2.0);
        }
    }

    public function testNoiseWindowEndsBeforeAnEarlyShot(): void
    {
        $recording = self::noise(24000, 0.001, 3);
        self::assertNull(Snr::noise($recording, lag: -10000));
        self::assertEquals(Snr::octaves(\array_slice($recording, 2400, 24000 - 2000 - 4800 - 2400)), Snr::noise($recording, lag: -2000));
        self::assertEquals(Snr::noise($recording), Snr::noise($recording, lag: 500));
    }

    public function testCombinedShotIsNoNeighbour(): void
    {
        $low = self::curve([30, 30, 28, 20, 8, -2, -10, -20]);
        $high = self::curve([-20, -10, 0, 6, 12, 30, 30, 30]);
        $both = self::curve(array_fill(0, 8, 30.0));
        $crossings = Snr::crossings([0 => $low, 1 => $high, 2 => $both], [0 => 500.0, 1 => 4000.0, 2 => null]);
        self::assertCount(1, $crossings);
        self::assertSame([0, 1], [$crossings[0]['low'], $crossings[0]['high']]);
    }

    public function testCrossingOfNeighboursByCentre(): void
    {
        $low = self::curve([30, 30, 28, 20, 8, -2, -10, -20]);
        $high = self::curve([-20, -10, 0, 6, 12, 30, 30, 30]);
        // The high way comes first, so the order follows the centres
        $crossings = Snr::crossings([0 => $high, 1 => $low], [0 => 4000.0, 1 => 500.0]);

        self::assertCount(1, $crossings);
        self::assertSame(1, $crossings[0]['low']);
        self::assertSame(0, $crossings[0]['high']);
        self::assertEqualsWithDelta(6.0, $crossings[0]['db'], 1e-9);
        self::assertGreaterThan(1000.0, $crossings[0]['hz']);
        self::assertLessThan(2000.0, $crossings[0]['hz']);
        self::assertSame([], Snr::crossings([0 => $low], [0 => 500.0, 1 => 4000.0]));
    }

    public function testCheckFlagsANoisyCrossingAndTakeSetKeepsTheNoise(): void
    {
        $set = self::set([self::curve([30, 30, 28, 20, 8, -2, -10, -20]), self::curve([-20, -10, 0, 6, 12, 30, 30, 30])]);
        $copy = TakeSet::fromArray(json_decode(json_encode($set->toArray(), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR));
        self::assertEquals($set->noise, $copy->noise);
        self::assertEquals($set->snr, $copy->snr);

        $rows = Check::report($copy);
        self::assertEqualsWithDelta(6.0, $rows[0]['snr'], 1e-9);
        self::assertContains('noisy', $rows[0]['flags']);
        self::assertContains('noisy', $rows[1]['flags']);

        $clean = Check::report(self::set([self::curve([40, 40, 40, 30, 20, 10, 0, 0]), self::curve([0, 0, 10, 20, 30, 40, 40, 40])]));
        self::assertNotContains('noisy', $clean[0]['flags']);
        self::assertNull(Check::report(self::set([]))[0]['snr']);
    }

    public function testSessionSectionOnTheFixtures(): void
    {
        $fixtures = \dirname(__DIR__).'/fixtures';
        $sections = array_column((new SessionReport(["$fixtures/home-bose", "$fixtures/home-bose-b"]))->sections(), null, 'id');
        self::assertNull($sections['noise']['svg']);
        self::assertStringContainsString('No take stores a noise reading', (string) $sections['noise']['note']);

        $take = json_decode((string) file_get_contents("$fixtures/home-bose-b/p1-align-1.json"), true, flags: \JSON_THROW_ON_ERROR);
        $take['noise'] = self::curve(array_fill(0, 8, -80.0));
        $take['shots'][0]['snr'] = self::curve([30, 30, 28, 20, 8, -2, -10, -20]);
        $take['shots'][1]['snr'] = self::curve([-20, -10, 0, 6, 12, 30, 30, 30]);
        $section = SessionNoise::section(['p1-align-1' => $take]);
        self::assertStringContainsString('<svg', $section['panels'][0]['svg'] ?? '');
        self::assertCount(1, $section['list']);
    }

    /**
     * Two shots, Out1 low and Out2 high, with the given SNR curves.
     *
     * @param list<list<array{hz: float, db: float}>> $snr
     */
    private static function set(array $snr): TakeSet
    {
        return new TakeSet(
            [new Shot('Out1', [8]), new Shot('Out2', [9])],
            [TransferFixture::coherent(Polarity::Normal, 100.0, 40, 2000), TransferFixture::coherent(Polarity::Normal, 100.0, 2000, 16000)],
            [new Levels(-20.0, -8.0, 0, 1), new Levels(-20.0, -8.0, 0, 1)],
            noise: [] === $snr ? null : self::curve(array_fill(0, 8, -80.0)),
            snr: $snr,
        );
    }
}
