<?php

namespace App\Tests\Tuning;

use App\Tuning\Check;
use App\Tuning\Snr;
use App\Tuning\TakeSet;
use PHPUnit\Framework\TestCase;

/**
 * The low-SNR verdict on real takes of the home rig: a muted mic (2026-12-11), the Bose crossover check at
 * −54 dBFS (2026-12-10) and a good Bose × headset take at A2.
 */
final class LowSnrTest extends TestCase
{
    public function testBestOctavePerShot(): void
    {
        self::assertSame([0.49, 0.38, 1.13], array_values(Snr::best(self::set('muted-mic')->snr)));
        self::assertSame([15.44, 13.08, 16.47], array_values(Snr::best(self::set('good')->snr)));
        self::assertSame([], Snr::best([]));
    }

    public function testOnlyTheMutedMicIsDead(): void
    {
        self::assertTrue(Snr::dead(self::set('muted-mic')->snr));
        self::assertFalse(Snr::dead(self::set('check-low-snr')->snr));
        self::assertFalse(Snr::dead(self::set('good')->snr));
        self::assertFalse(Snr::dead([]));
    }

    public function testWarnsPerLowShot(): void
    {
        $low = self::set('check-low-snr');
        $warnings = Snr::warnings($low->shots, $low->snr);
        self::assertCount(1, $warnings);
        self::assertStringStartsWith('Shot Out1: low SNR, best octave +7.2 dB', $warnings[0]);
        $good = self::set('good');
        self::assertSame([], Snr::warnings($good->shots, $good->snr));
    }

    public function testCheckSaysLowSnrInsteadOfDead(): void
    {
        $rows = array_column(Check::report(self::set('check-low-snr')), 'flags', 'output');
        self::assertContains('low SNR', $rows['Out1']);
        self::assertNotContains('dead', $rows['Out1']);
    }

    private static function set(string $name): TakeSet
    {
        return TakeSet::fromArray(json_decode((string) file_get_contents(__DIR__.'/../fixtures/low-snr/'.$name.'.json'), true, flags: \JSON_THROW_ON_ERROR));
    }
}
