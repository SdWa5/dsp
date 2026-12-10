<?php

namespace App\Tests\Tuning;

use App\Tuning\Dsp;
use App\Tuning\Shot;
use PHPUnit\Framework\TestCase;

final class DspTest extends TestCase
{
    public function testDspOneKeepsTheChannelIndices(): void
    {
        self::assertSame(8, Dsp::parse('out1'));
        self::assertSame(15, Dsp::parse('OUT8'));
        self::assertSame('Out1', Dsp::label(8));
        self::assertSame('out8', Dsp::name(15));
    }

    public function testFurtherDspsAddTheStride(): void
    {
        $index = Dsp::parse('dsp2:out3');

        self::assertSame(26, $index);
        self::assertSame(2, Dsp::dsp($index));
        self::assertSame(10, Dsp::channel($index));
        self::assertSame('DSP2 Out3', Dsp::label($index));
        self::assertSame('dsp2:out3', Dsp::name($index));
        self::assertSame($index, Dsp::parse(Dsp::name($index)));
        self::assertTrue(Dsp::isOutput($index));
    }

    public function testInputsAndUnknownDspsAreNoOutputs(): void
    {
        self::assertFalse(Dsp::isOutput(Dsp::parse('dsp2:in1')));
        self::assertFalse(Dsp::isOutput(Dsp::MAX * Dsp::STRIDE + 8));

        $this->expectException(\OutOfRangeException::class);
        Dsp::parse('dsp9:out1');
    }

    public function testAShotNamesOutputsOfSeveralDsps(): void
    {
        $shot = Shot::parse('out1, dsp2:out1');

        self::assertSame([8, 24], $shot->outputs);
        self::assertSame('Out1+DSP2 Out1', $shot->label);
    }
}
