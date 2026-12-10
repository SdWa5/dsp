<?php

namespace App\Tests\Tuning;

use App\Tuning\RigGeometry;
use PHPUnit\Framework\TestCase;

/**
 * Uncertainty propagation, derived values of the home rig and the consistency checks of RigGeometry.
 */
final class RigGeometryTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../fixtures/home-bose/geometry.json';

    public function testSumAddsUncertaintiesInQuadrature(): void
    {
        $geometry = self::geometry(['a' => [3.0, 0.3], 'b' => [4.0, 0.4]]);

        $result = $geometry->propagate(static fn (array $v): float => $v['a'] + $v['b'], ['a', 'b']);

        self::assertNotNull($result);
        [$value, $sigma] = $result;

        self::assertEqualsWithDelta(7.0, $value, 1e-9);
        self::assertEqualsWithDelta(0.5, $sigma, 1e-6);
    }

    public function testProductScalesRelativeUncertainties(): void
    {
        $geometry = self::geometry(['a' => [10.0, 0.1], 'b' => [20.0, 0.4]]);

        $result = $geometry->propagate(static fn (array $v): float => $v['a'] * $v['b'], ['a', 'b']);

        self::assertNotNull($result);
        [$value, $sigma] = $result;

        // relative 1 % and 2 % give √5 % of 200
        self::assertEqualsWithDelta(200.0, $value, 1e-9);
        self::assertEqualsWithDelta(200 * sqrt(0.01 ** 2 + 0.02 ** 2), $sigma, 1e-6);
    }

    public function testMissingReadingLeavesTheValueOut(): void
    {
        $geometry = self::geometry(['a' => [null, 0.1]]);

        self::assertNull($geometry->propagate(static fn (array $v): float => $v['a'], ['a']));
        self::assertSame(['a'], $geometry->missing());
    }

    public function testHomeRigDerivedValues(): void
    {
        $derived = self::byName(RigGeometry::fromFile(self::FIXTURE)->derived());

        self::assertEqualsWithDelta(128.6, $derived['woofer spacing']['value'], 0.05);
        // √(0.2² + (2 × 0.1)² + (2 × 0.2)² + (2 × 0.05)²): table width, box width, woofer reading, side wall
        self::assertEqualsWithDelta(0.5, $derived['woofer spacing']['uncertainty'], 1e-6);
        self::assertEqualsWithDelta(90.7, $derived['woofer height above floor']['value'], 0.05);
        self::assertEqualsWithDelta(118.9, $derived['mic to each woofer, planned']['value'], 0.05);
        self::assertEqualsWithDelta(1.7, $derived['box bottom wall']['value'], 0.05);
        self::assertEqualsWithDelta(2.9, $derived['floor reflection']['value'], 0.05);
        self::assertEqualsWithDelta(2.8, $derived['wall behind speakers reflection']['value'], 0.05);
        // readings 3 and 4 as set on 2026-12-08: 127 and 142
        self::assertEqualsWithDelta(-15.0, $derived['mic to Out1 − mic to Out2']['value'], 1e-6);
        self::assertEqualsWithDelta(-21.0, $derived['Out1 arrives later than Out2']['value'], 0.5);
        self::assertEqualsWithDelta(-16.0, $derived['mic off-centre toward Out2']['value'], 0.5);
    }

    public function testHomeRigChecksPass(): void
    {
        $checks = RigGeometry::fromFile(self::FIXTURE)->checks();

        self::assertCount(2, $checks);
        foreach ($checks as $check) {
            self::assertTrue($check['ok'], $check['name']);
        }
    }

    public function testTableDepthOffByThirtyCentimetresFailsTheCheck(): void
    {
        $data = json_decode((string) file_get_contents(self::FIXTURE), true, flags: \JSON_THROW_ON_ERROR);
        $data['measured']['table.depth']['value'] = 76.7;

        $checks = RigGeometry::fromArray($data)->checks();

        self::assertFalse($checks[0]['ok']);
        self::assertEqualsWithDelta(30.0, $checks[0]['difference'], 0.01);
    }

    public function testMicReadingsGiveOffsetAndArrivalDifference(): void
    {
        $data = json_decode((string) file_get_contents(self::FIXTURE), true, flags: \JSON_THROW_ON_ERROR);
        $data['measured']['mic.to_woofer.out1']['value'] = 119.4;
        $data['measured']['mic.to_woofer.out2']['value'] = 118.4;

        $derived = self::byName(RigGeometry::fromArray($data)->derived());

        // 1 cm path difference is 1.40 samples at 20 °C; (119.4² − 118.4²) / (2 × 128.6) = 0.92 cm
        self::assertEqualsWithDelta(1.40, $derived['Out1 arrives later than Out2']['value'], 0.01);
        self::assertEqualsWithDelta(0.92, $derived['mic off-centre toward Out2']['value'], 0.01);
    }

    public function testUnknownBasisIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RigGeometry::fromArray(['measured' => ['a' => ['value' => 1, 'uncertainty' => 0.1, 'basis' => 'guess']]]);
    }

    public function testTapedWooferSpacingReplacesTheCornerLayout(): void
    {
        $derived = self::byName(RigGeometry::fromFile(__DIR__.'/../fixtures/home-bose-c/geometry-d1.json')->derived());

        self::assertEqualsWithDelta(29.3, $derived['woofer spacing']['value'], 1e-6);
        self::assertSame('taped woofer centre to centre', $derived['woofer spacing']['formula']);
        self::assertEqualsWithDelta(-1.4, $derived['Out1 arrives later than Out2']['value'], 0.1);
    }

    /**
     * @param array<string, array{?float, float}> $readings
     */
    private static function geometry(array $readings): RigGeometry
    {
        $measured = [];
        foreach ($readings as $key => [$value, $sigma]) {
            $measured[$key] = ['value' => $value, 'uncertainty' => $sigma, 'basis' => 'assumed', 'how' => ''];
        }

        return new RigGeometry('test', $measured);
    }

    /**
     * @param list<array{name: string, value: float, uncertainty: float, unit: string, formula: string}> $rows
     *
     * @return array<string, array{name: string, value: float, uncertainty: float, unit: string, formula: string}>
     */
    private static function byName(array $rows): array
    {
        return array_column($rows, null, 'name');
    }
}
