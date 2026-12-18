<?php

declare(strict_types=1);

namespace App\Tests\Stack;

use App\Model\Device;
use App\Protocol\Scale;
use App\Stack\Stack;
use App\Stack\StackPath;
use PHPUnit\Framework\TestCase;

/** Response and routing oracles for the combined stack. */
final class StackTest extends TestCase
{
    private const PRESET = 'files/presets/2026-12-17-optimal-order';
    private const FEED = ['out5' => 'A', 'out6' => 'B'];
    private const LABELS = ['out3' => 'SKRAM', 'out4' => 'Flexy', 'out5' => 'Top L', 'out6' => 'Top R'];

    /** An LR crossover is down 6 dB at its corner. */
    public function testLowPass(): void
    {
        $index = Scale::hzToIndex(185);
        $path = $this->path(['lpf' => ['slope' => 10, 'freq' => $index]]);

        self::assertEqualsWithDelta(-6.02, $path->db(Scale::indexToHz($index)), 0.05);
        self::assertEqualsWithDelta(0, $path->db(20), 0.05);
    }

    /** The DCX woofer uses separate Butterworth and LR corners. */
    public function testDcxLowCorners(): void
    {
        $path = $this->path([], $this->dcx());

        self::assertEqualsWithDelta(-6.02, $path->db(2510), 0.1);
        self::assertEqualsWithDelta(-3.01, $path->db(184), 0.1);
    }

    /** Output gains from both devices contribute to magnitude. */
    public function testDcxHighGain(): void
    {
        $stack = Stack::build(['outputs' => [['gain' => 270]]], $this->dcx(), ['out1' => 'A'], ['out1' => 'Top']);

        self::assertEqualsWithDelta(-4.2, $stack->paths()[1]->db(10000), 0.1);
    }

    /** Pure delay is optional in phase and additive across rates. */
    public function testDelay(): void
    {
        $values = $this->flatDcx();
        $values['outputs'][1]['delay_ms'] = 1.5;
        $values['outputs'][1]['delay_on'] = true;
        self::assertSame(8.0, $this->path(['delay' => 384])->delayMs());

        $path = $this->path(['delay' => 384], $values);
        self::assertSame(9.5, $path->delayMs());
        foreach ([50, 500, 5000] as $frequency) {
            self::assertEqualsWithDelta(0, $path->degrees($frequency), 0.5);
            $phase = rad2deg(atan2(sin(-2 * M_PI * $frequency * 0.0095), cos(-2 * M_PI * $frequency * 0.0095)));
            self::assertEqualsWithDelta($phase, $path->degrees($frequency, true), 0.5);
        }
    }

    /** Both polarity controls contribute to the path polarity. */
    public function testPolarity(): void
    {
        $values = $this->flatDcx();
        $path = $this->path(['phase' => true], $values);

        self::assertTrue($path->inverted);
        self::assertEqualsWithDelta(180, abs($path->degrees(1000)), 0.5);

        $values['outputs'][1]['polarity'] = 'Inverted';
        $path = $this->path(['phase' => true], $values);
        self::assertFalse($path->inverted);
        self::assertEqualsWithDelta(0, $path->degrees(1000), 0.5);
    }

    /** The phase control produces a warning and leaves the path available. */
    public function testDcxPhaseWarning(): void
    {
        $values = $this->flatDcx();
        $values['outputs'][1]['phase'] = 90;
        $path = $this->path([], $values);

        self::assertContains('phase 90° not modelled', $path->warnings);
        self::assertEqualsWithDelta(0, $path->degrees(1000), 0.5);
    }

    /** Unsupported crossover labels are reported verbatim. */
    public function testUnknownFilter(): void
    {
        $values = $this->flatDcx();
        $values['outputs'][1]['highpass_filter'] = 'unknown';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown');
        $this->path([], $values);
    }

    /** Default routing produces the six speaker paths and lists muted outputs. */
    public function testPresetPair(): void
    {
        $device = Device::fromDump((string) file_get_contents(self::PRESET.'.bin'))->toArray();
        $stack = Stack::build($device, $this->dcx(), self::FEED, self::LABELS);

        self::assertSame(
            ['SKRAM', 'Flexy', 'Top L · Left Low', 'Top L · Left Hi', 'Top R · Right Low', 'Top R · Right Hi'],
            array_map(static fn (StackPath $path): string => $path->label, $stack->paths()),
        );
        self::assertCount(2, array_filter($stack->muted(), static fn (string $label): bool => str_contains($label, 'Full-range')));
    }

    /** Filter and EQ cells give 8x8 frequencies to 0.1 Hz and Q to 0.01, never the raw float. */
    public function testSettingsText(): void
    {
        $device = Device::fromDump((string) file_get_contents(self::PRESET.'.bin'))->toArray();
        $cells = [];
        foreach (Stack::build($device, $this->dcx(), self::FEED, self::LABELS)->paths() as $path) {
            foreach ($path->rows() as $row) {
                array_push($cells, ...array_values($row));
            }
        }

        self::assertContains('LK -24 at 185.1 Hz', $cells);
        foreach ($cells as $cell) {
            self::assertDoesNotMatchRegularExpression('/\d\.\d{2,} Hz|Q \d+\.\d{3,}/', $cell);
        }
    }

    /**
     * @param array<string, mixed>      $output
     * @param array<string, mixed>|null $values
     */
    private function path(array $output, ?array $values = null): StackPath
    {
        $stack = Stack::build(
            ['outputs' => [$output + ['gain' => 280]]],
            $values,
            null === $values ? [] : ['out1' => 'A'],
            ['out1' => 'Test'],
        );

        return $stack->paths()[0];
    }

    /** @return array<string, mixed> */
    private function dcx(): array
    {
        return json_decode((string) file_get_contents(self::PRESET.'.dcx.json'), true, flags: \JSON_THROW_ON_ERROR)['values'];
    }

    /** @return array<string, mixed> */
    private function flatDcx(): array
    {
        $values = $this->dcx();
        $values['outputs'] = [1 => array_replace($values['outputs'][1], ['highpass_filter' => 'off', 'lowpass_filter' => 'off'])];

        return $values;
    }
}
