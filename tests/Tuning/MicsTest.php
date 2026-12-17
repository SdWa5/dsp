<?php

namespace App\Tests\Tuning;

use App\Measurement\Calibration;
use App\Measurement\Levels;
use App\Measurement\MicMatch;
use App\Measurement\Polarity;
use App\Measurement\Transfer;
use App\Tuning\ComplexResponse;
use App\Tuning\Mics;
use App\Tuning\Shot;
use App\Tuning\TakeSet;
use PHPUnit\Framework\TestCase;

/**
 * Several mics in one take: the power average of their magnitudes, the polarity rule, and the take JSON that keeps
 * the first mic where one-mic readers find it.
 */
final class MicsTest extends TestCase
{
    public function testOneMicIsTheFirstMicsOwnCurve(): void
    {
        $set = self::take([[0.0, -3.0]]);

        self::assertSame(1, $set->micCount());
        self::assertEquals(ComplexResponse::fromTransfer($set->transfers[1])->smoothed(1 / 6), Mics::magnitude($set, 1, 1 / 6));
        self::assertSame($set->transfers[0]->bands, Mics::bands($set, 0));
    }

    public function testSeveralMicsGiveThePowerAverage(): void
    {
        // Three mics at 0, -6 and -20 dB: 10 log10((1 + 0.25 + 0.01) / 3) dB
        $set = self::take([[0.0, 0.0], [-6.0206, -6.0206], [-20.0, -20.0]]);
        $expected = 10 * log10((1 + 0.25 + 0.01) / 3);

        self::assertSame(3, $set->micCount());
        $magnitude = Mics::magnitude($set, 0, 1 / 6);
        foreach ($magnitude->db as $db) {
            self::assertEqualsWithDelta($expected, $db, 1e-3);
        }
        foreach (Mics::bands($set, 1) as $band) {
            self::assertEqualsWithDelta($expected, $band['db'], 1e-3);
            self::assertSame(0.9, $band['coherence']);
        }
    }

    public function testASilentMicIsLeftOutOfTheBandAverage(): void
    {
        // Two mics at 0 dB and a third at the floor: the band reads 0 dB, not 10 log10(2 / 3) dB
        $set = self::take([[0.0, 0.0], [0.0, 0.0], [Levels::FLOOR, Levels::FLOOR]]);

        foreach (Mics::bands($set, 0) as $band) {
            self::assertEqualsWithDelta(0.0, $band['db'], 1e-3);
            self::assertSame(0.9, $band['coherence']);
        }

        // With every mic silent the band stays silent
        $silent = self::take([[Levels::FLOOR, Levels::FLOOR], [Levels::FLOOR, Levels::FLOOR]]);
        self::assertSame(Levels::FLOOR, Mics::bands($silent, 0)[1]['db']);
    }

    public function testBandsPairByFrequency(): void
    {
        // Mic 2 lacks the 1 kHz band: 1 kHz is mic 1 alone, 1.25 kHz the average of 0 and -6 dB
        $data = self::take([[0.0, 0.0], [-6.0206, -6.0206]])->toArray();
        unset($data['shots'][0]['mics'][0]['transfer']['bands'][1]);
        $bands = Mics::bands(TakeSet::fromArray(json_decode(json_encode($data, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR)), 0);

        self::assertSame([100.0, 1000.0, 1259.9], array_column($bands, 'hz'));
        self::assertEqualsWithDelta(0.0, $bands[1]['db'], 1e-3);
        self::assertEqualsWithDelta(10 * log10(1.25 / 2), $bands[2]['db'], 1e-3);
    }

    public function testEachMicLosesItsCalibrationBeforeTheAverage(): void
    {
        // Mic 2 reads 2 dB above mic 1; the file mic-match writes for it takes them off, so the average is mic 1 alone
        $plain = self::take([[0.0, 0.0], [2.0, 2.0]]);
        $curve = Calibration::parse(MicMatch::file([['hz' => 100.0, 'label' => '100', 'db' => 2.0], ['hz' => 10000.0, 'label' => '10k', 'db' => 2.0]]));
        $set = new TakeSet($plain->shots, $plain->transfers, $plain->levels, inputs: $plain->inputs, mics: $plain->mics, calibrations: [1 => $curve]);

        self::assertEqualsWithDelta(10 * log10((1 + 10 ** 0.2) / 2), Mics::bands($plain, 0)[0]['db'], 1e-3);
        foreach (Mics::magnitude($set, 0, 1 / 6)->db as $db) {
            self::assertEqualsWithDelta(0.0, $db, 1e-3);
        }
        foreach (Mics::bands($set, 1) as $band) {
            self::assertEqualsWithDelta(0.0, $band['db'], 1e-3);
        }
        self::assertEqualsWithDelta(0.0, Mics::magnitude($set->forMic(1), 0, 1 / 6)->db[100], 1e-3);
        // The transfers stay as recorded for align and phase
        self::assertSame($plain->mics, $set->mics);

        // The take JSON keeps the curve, because the system step reads its takes back
        $read = TakeSet::fromArray(json_decode(json_encode($set->toArray(), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR));
        self::assertEquals($curve, $read->calibrations[1]);
        self::assertEqualsWithDelta(0.0, Mics::bands($read, 1)[1]['db'], 1e-3);
    }

    public function testACalibrationOfAMissingMicIsRefused(): void
    {
        $plain = self::take([[0.0, 0.0]]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The take has no mic 2 to calibrate.');
        new TakeSet($plain->shots, $plain->transfers, $plain->levels, calibrations: [1 => Calibration::parse("100 1\n1000 1\n")]);
    }

    public function testOppositePolaritiesRefuse(): void
    {
        Mics::agree('Out1', ['input 1' => Polarity::Normal, 'input 2' => Polarity::Unclear, 'input 3' => Polarity::Normal]);
        Mics::agree('high against low', ['input 1' => true, 'input 2' => true]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The mics disagree on the polarity of Out1 (input 1 normal, input 2 inverted)');
        Mics::agree('Out1', ['input 1' => Polarity::Normal, 'input 2' => Polarity::Inverted]);
    }

    public function testSpreadNeedsTwoValues(): void
    {
        self::assertNull(Mics::spread([1.5, null]));
        self::assertEqualsWithDelta(3.0, Mics::spread([1.0, 4.0, 2.5, null]), 1e-9);
    }

    public function testTheTakeJsonKeepsEveryMic(): void
    {
        $set = self::take([[0.0, -1.0], [-3.0, -4.0], [-6.0, -7.0]]);
        $data = json_decode(json_encode($set->toArray(), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame([1, 2, 3], $data['mic_inputs']);
        self::assertSame([2, 3], array_column($data['shots'][0]['mics'], 'input'));
        self::assertEquals(-4.0, $data['shots'][1]['mics'][0]['levels']['rms']);
        $read = TakeSet::fromArray($data);
        self::assertSame(3, $read->micCount());
        self::assertSame('input 3', $read->micLabel(2));
        self::assertSame(-7.0, $read->forMic(2)->levels[1]->rms);
        self::assertSame(-1.0, $read->levels[1]->rms);
    }

    public function testAOneMicTakeHasNoMicKeysAndAnOldTakeLoads(): void
    {
        $data = self::take([[0.0, -1.0]])->toArray();
        self::assertArrayNotHasKey('mic_inputs', $data);
        self::assertArrayNotHasKey('mics', $data['shots'][0]);

        $old = TakeSet::read(__DIR__.'/../fixtures/home-bose-b/p1-align-2.json');
        self::assertSame(1, $old->micCount());
        self::assertSame('mic 1', $old->micLabel(0));
        self::assertSame($old, $old->forMic(0));
    }

    public function testAMicRecordOnTheWrongInputIsRefused(): void
    {
        // Mics 2 and 3 swapped in one shot would otherwise load as each other
        $data = self::take([[0.0, -1.0], [-3.0, -4.0], [-6.0, -7.0]])->toArray();
        $data['shots'][1]['mics'] = array_reverse($data['shots'][1]['mics']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A shot of the take holds input 3 where mic 2 on input 2 belongs.');
        TakeSet::fromArray($data);
    }

    public function testAShotWithoutItsFurtherMicIsRefused(): void
    {
        $data = self::take([[0.0, -1.0], [-3.0, -4.0]])->toArray();
        unset($data['shots'][1]['mics']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A shot of the take misses mic 2.');
        TakeSet::fromArray($data);
    }

    /**
     * A take of two shots, Out1 and Out2, with one mic per entry of $mics: each the flat levels of both shots in dB.
     *
     * @param non-empty-list<array{float, float}> $mics
     */
    private static function take(array $mics): TakeSet
    {
        $shots = [new Shot('Out1', [8]), new Shot('Out2', [9])];
        $further = [];
        foreach (\array_slice($mics, 1) as $m => $levels) {
            $further[] = [
                'transfers' => array_map(static fn (float $db): Transfer => self::flat($db, 0.9), $levels),
                'levels' => array_map(static fn (float $db): Levels => new Levels($db, $db + 10, 0, 96000), $levels),
                'snr' => [],
            ];
        }

        return new TakeSet(
            $shots,
            array_map(static fn (float $db): Transfer => self::flat($db, 0.99), $mics[0]),
            array_map(static fn (float $db): Levels => new Levels($db, $db + 10, 0, 96000), $mics[0]),
            inputs: [] === $further ? [] : range(1, \count($mics)),
            mics: $further,
        );
    }

    /**
     * A transfer flat at $db from 0 Hz to 24 kHz on 512 bins, with its third octaves at the same level.
     */
    private static function flat(float $db, float $coherence): Transfer
    {
        $freqs = array_map(static fn (int $k): float => $k * 46.875, range(0, 512));
        $bands = array_map(static fn (float $hz): array => ['hz' => $hz, 'label' => $hz.'Hz', 'db' => $db, 'phase' => 0.0, 'coherence' => $coherence], [100.0, 1000.0, 1259.9210498948732]);

        return new Transfer(48000, 0, 0.0, 0.0, Polarity::Normal, 0.0, 40.0, 16, $freqs, array_fill(0, 513, $db), array_fill(0, 513, 0.0), array_fill(0, 513, $coherence), $bands, [], 0);
    }
}
