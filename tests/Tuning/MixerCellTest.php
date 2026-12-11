<?php

namespace App\Tests\Tuning;

use App\Tuning\MixerCell;
use PHPUnit\Framework\TestCase;

final class MixerCellTest extends TestCase
{
    public function testBoseWithHeadsetMic(): void
    {
        $calls = [];
        MixerCell::apply('bose', 'headset', static function (array $arguments) use (&$calls): void {
            $calls[] = implode(' ', $arguments);
        });
        self::assertSame([
            '-q -c PCH sset Master 87 unmute',
            '-q -c PCH sset Headphone 0dB unmute',
            '-q -c PCH sset Speaker mute',
            '-q -c PCH cset numid=6 2',
            '-q -c PCH sset Front Mic Boost 3',
            '-q -c PCH sset Capture 0dB cap',
        ], $calls);
    }

    public function testNotebookWithInternalMic(): void
    {
        $lines = array_map(static fn (array $arguments): string => implode(' ', $arguments), MixerCell::commands('notebook', 'internal'));
        self::assertContains('-q -c PCH sset Headphone mute', $lines);
        self::assertContains('-q -c PCH sset Speaker 87 unmute', $lines);
        self::assertContains('-q -c PCH cset numid=6 0', $lines);
        self::assertContains('-q -c PCH sset Capture 63 cap', $lines);
    }

    public function testUnknownCell(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MixerCell::commands('tv', 'headset');
    }
}
