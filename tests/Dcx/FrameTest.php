<?php

namespace App\Tests\Dcx;

use App\Dcx\DcxException;
use App\Dcx\Frame;
use PHPUnit\Framework\TestCase;

/**
 * Frames against the bytes of the DuinoDCX sources (Ultradrive.cpp lines 152-170) and dcx-ui parser.js.
 */
final class FrameTest extends TestCase
{
    public function testRequestsMatchDuinoDcx(): void
    {
        self::assertSame('f0002032200e40f7', self::hex(Frame::search()));
        self::assertSame('f0002032000e440000f7', self::hex(Frame::ping(0)));
        self::assertSame('f0002032000e3f0c00f7', self::hex(Frame::transmitMode(0)));
        self::assertSame('f0002032000e50010000f7', self::hex(Frame::dump(0, 0)));
        self::assertSame('f0002032030e50010001f7', self::hex(Frame::dump(3, 1)));
    }

    /**
     * dcx-ui serializeCommands(): count, then channel, parameter, value / 128, value % 128 per change.
     */
    public function testDirectCommandAsDcxUi(): void
    {
        // OUT2 (channel 6) gain -3 dB: raw (−3 − −15) / 0.1 = 120; OUT2 short delay 2232 mm: raw 1116 = 8·128 + 92
        $frame = Frame::direct(0, [[6, 2, 120], [6, 75, 1116]]);

        self::assertSame('f0002032000e200206020078064b085cf7', self::hex($frame));
    }

    public function testDirectCommandRefusesOutOfRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Frame::direct(0, [[11, 2, 0]]);
    }

    public function testDirectCommandRefusesTooManyChanges(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Frame::direct(0, array_fill(0, Frame::MAX_CHANGES + 1, [5, 3, 1]));
    }

    public function testSplitDropsNoiseAndKeepsTheIncompleteRest(): void
    {
        $buffer = "\x01\x02".Frame::ping(0)."\x55".Frame::dump(0, 1)."\xF0\x00\x20";

        $frames = Frame::split($buffer);

        self::assertSame([Frame::ping(0), Frame::dump(0, 1)], $frames);
        self::assertSame("\xF0\x00\x20", $buffer);
    }

    public function testSplitResyncsWhenAFrameLostItsEnd(): void
    {
        $truncated = substr(Frame::dump(0, 0), 0, -1);
        $buffer = $truncated.Frame::ping(0).$truncated;

        $frames = Frame::split($buffer);

        self::assertSame([Frame::ping(0)], $frames);
        self::assertSame($truncated, $buffer);
    }

    public function testSplitDropsOverlongFrames(): void
    {
        $long = "\xF0".str_repeat("\x01", Frame::MAX_LENGTH);
        $buffer = $long."\xF7".Frame::ping(0).$long;

        $frames = Frame::split($buffer);

        self::assertSame([Frame::ping(0)], $frames);
        self::assertSame('', $buffer);
    }

    public function testParseSearchAndPing(): void
    {
        $port = new FakePort(FieldState::neutral(), 'Tecnare');
        $port->write(Frame::search());
        $search = $port->read(0.1);
        $port->write(Frame::ping(0));
        $ping = $port->read(0.1);

        self::assertSame(['id' => 0, 'version' => '1.21', 'name' => 'Tecnare'], Frame::parseSearch($search));
        $levels = Frame::parsePing($ping);
        self::assertSame(['level' => -10, 'limited' => false], $levels['inputs']['A']);
        self::assertSame(['level' => null, 'limited' => false], $levels['inputs']['B']);
        self::assertSame(['level' => 0, 'limited' => true], $levels['inputs']['C']);
        self::assertSame(['level' => -40, 'limited' => false], $levels['outputs'][6]);
    }

    public function testParseRefusesOtherFrames(): void
    {
        $this->expectException(DcxException::class);

        Frame::parsePing(Frame::ping(0));
    }

    private static function hex(string $bytes): string
    {
        return bin2hex($bytes);
    }
}
