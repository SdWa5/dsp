<?php

namespace App\Tests\Tuning;

use App\Measurement\WavReader;
use App\Tuning\Countdown;
use PHPUnit\Framework\TestCase;

final class CountdownTest extends TestCase
{
    public function testTheCuesComeEveryTenSecondsAndEachOfTheLastFive(): void
    {
        self::assertSame([30 => 'chime', 20 => 'count', 10 => 'count', 5 => 'count', 4 => 'count', 3 => 'count', 2 => 'count', 1 => 'count'], Countdown::cues(30));
        self::assertSame([7 => 'chime', 5 => 'count', 4 => 'count', 3 => 'count', 2 => 'count', 1 => 'count'], Countdown::cues(7));
        self::assertSame([1 => 'chime'], Countdown::cues(1));
        self::assertSame([], Countdown::cues(0));
    }

    public function testRunCuesInOrderAndWaitsTheWholeLead(): void
    {
        $log = [];
        $countdown = new Countdown(
            static function (int $remaining, string $what) use (&$log): void {
                $log[] = $what.' '.$remaining;
            },
            static function (int $seconds) use (&$log): void {
                $log[] = 'sleep '.$seconds;
            },
        );

        $countdown->run(12);

        self::assertSame(12, \count(array_filter($log, static fn (string $l): bool => str_starts_with($l, 'sleep'))));
        self::assertSame(['chime 12', 'count 10', 'count 5', 'count 4', 'count 3', 'count 2', 'count 1'], array_values(array_filter($log, static fn (string $l): bool => !str_starts_with($l, 'sleep'))));
        self::assertSame('count 1', $log[\count($log) - 2], 'the last cue one second before the start');
    }

    public function testTheBeepIsShortAndNotClipped(): void
    {
        $file = sys_get_temp_dir().'/countdown-beep-'.bin2hex(random_bytes(4)).'.wav';
        try {
            Countdown::writeBeep($file);
            $samples = WavReader::parse((string) file_get_contents($file), 1)['samples'];

            self::assertCount(3840, $samples, '80 ms at 48 kHz');
            self::assertEqualsWithDelta(10 ** (-12 / 20), max(array_map('abs', $samples)), 0.01);
            self::assertEqualsWithDelta(0.0, $samples[0], 1e-4, 'faded in');
        } finally {
            @unlink($file);
        }
    }

    public function testAnUnknownCueIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The cue is one of beep, speech');

        Countdown::player('default', 'chime.wav', 'whistle', '/nonexistent/beep.wav');
    }
}
