<?php

namespace App\Tests\Tuning;

use App\Tuning\SessionContext;
use PHPUnit\Framework\TestCase;

final class SessionContextTest extends TestCase
{
    public function testChartsContextBesideSnrAndCoherenceAndFlagsChangedTakes(): void
    {
        $contexts = [
            'b' => self::context('2026-12-11T10:02:00', 6000.0, 90, 'p2'),
            'a' => self::context('2026-12-11T10:01:00', 4000.0, 80, null),
            'c' => self::context('2026-12-11T10:03:00', 4100.0, 81, null),
        ];
        $takes = [
            'a' => ['shots' => [self::shot([3.0, 12.0], 0.8), self::shot([20.0], 0.6)]],
            'b' => ['shots' => [self::shot([9.0], 0.9)]],
        ];

        $section = SessionContext::section($contexts, $takes);

        self::assertSame('1 of 3 takes with changed context', $section['result']);
        self::assertSame(['b: position p2 — changed'], $section['list']);
        self::assertSame(['Mean fan speed over the take', 'Peak CPU package temperature over the take', 'Worst shot SNR', 'Mean coherence over the shots'], array_column($section['panels'] ?? [], 'title'));
        self::assertStringContainsString('<svg', $section['panels'][0]['svg'] ?? '');
    }

    public function testQualityIsTheWeakestShotAndTheMeanCoherence(): void
    {
        self::assertEqualsWithDelta(['snr' => 12.0, 'coherence' => 0.7], SessionContext::quality(['shots' => [self::shot([3.0, 12.0], 0.8), self::shot([20.0], 0.6)]]), 1e-9);
        self::assertSame(['snr' => null, 'coherence' => null], SessionContext::quality(null));
    }

    public function testNoContextNamesTheCommand(): void
    {
        self::assertStringContainsString('tune context --thermal', (string) SessionContext::section([])['note']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function context(string $to, float $fan, int $pkg, ?string $position): array
    {
        return ['span' => ['to' => $to], 'thermal_summary' => ['fan_rpm' => $fan, 'pkg_c_max' => $pkg, 'throttled' => false], 'position' => $position];
    }

    /**
     * @param list<float> $snr
     *
     * @return array<string, mixed>
     */
    private static function shot(array $snr, float $coherence): array
    {
        return ['snr' => array_map(static fn (float $db): array => ['hz' => 1000.0, 'db' => $db], $snr), 'transfer' => ['coherence' => $coherence]];
    }
}
