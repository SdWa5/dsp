<?php

namespace App\Tests\Measurement;

use App\Measurement\Agreement;
use App\Measurement\Levels;
use PHPUnit\Framework\TestCase;

final class AgreementTest extends TestCase
{
    /**
     * @param array<string, float> $mic       dB by band
     * @param array<string, float> $reference
     *
     * @return array<string, mixed>
     */
    private static function take(array $mic, array $reference = []): array
    {
        $hz = ['50Hz' => 50.1, '1kHz' => 1000.0, '20kHz' => 19952.6];
        $bands = static fn (array $levels): array => ['bands' => array_map(static fn (string $label, float $at): array => ['hz' => $at, 'label' => $label, 'db' => $levels[$label] ?? -40.0], array_keys($hz), $hz)];

        return ['reference_input' => 6, 'channels' => ['2' => $bands($mic), '6' => $bands($reference)]];
    }

    public function testTheLimitIsOneDecibelBetweenTwoTakes(): void
    {
        $good = Agreement::of([self::take([]), self::take(['1kHz' => -40.9]), self::take(['1kHz' => -40.4])]);
        self::assertSame(['accepted' => true, 'inputs' => [2 => ['spread' => 0.9, 'band' => '1 kHz', 'accepted' => true]]], $good);
        self::assertSame('accepted', Agreement::text($good));

        $bad = Agreement::of([self::take([]), self::take(['50Hz' => -41.1])]);
        self::assertFalse($bad['accepted']);
        self::assertSame('not accepted: IN2 1.10 dB at 50 Hz', Agreement::text($bad));
    }

    public function testAChangeOfTheReferenceCancels(): void
    {
        self::assertSame(0.0, Agreement::of([self::take([]), self::take(['1kHz' => -43.0], ['1kHz' => -43.0])])['inputs'][2]['spread']);
    }

    public function testQuietAndOuterBandsDoNotCount(): void
    {
        self::assertTrue(Agreement::of([self::take(['50Hz' => -55.0]), self::take(['50Hz' => -59.0])])['accepted']);
        self::assertTrue(Agreement::of([self::take([]), self::take(['20kHz' => -43.0])])['accepted']);
    }

    public function testASilentBandIsNotAccepted(): void
    {
        $agreement = Agreement::of([self::take([]), self::take(['1kHz' => Levels::FLOOR])]);

        self::assertFalse($agreement['accepted']);
        self::assertSame('1 kHz', $agreement['inputs'][2]['band']);
    }

    public function testOneTakeIsRefused(): void
    {
        $this->expectExceptionMessage('Two takes are needed');
        Agreement::of([self::take([])]);
    }

    public function testTakesWithoutAReferenceAreRefused(): void
    {
        $this->expectExceptionMessage('without a reference input');
        Agreement::of([['reference_input' => null] + self::take([]), self::take([])]);
    }
}
