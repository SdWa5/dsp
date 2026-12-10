<?php

namespace App\Tests\Measurement;

use App\Measurement\CaptureSource;
use PHPUnit\Framework\TestCase;

/**
 * The card's capture source through a fake amixer.
 */
final class CaptureSourceTest extends TestCase
{
    private const CGET = <<<'TXT'
        numid=6,iface=MIXER,name='Capture Source'
          ; type=ENUMERATED,access=rw------,values=1,items=3
          ; Item #0 'Internal Mic'
          ; Item #1 'Headset Mic'
          ; Item #2 'Front Mic'
          : values=%d
        TXT;

    public function testCardOfADevice(): void
    {
        self::assertSame('PCH', CaptureSource::card('plughw:CARD=PCH,DEV=0'));
        self::assertSame('UMC1820', CaptureSource::card('hw:CARD=UMC1820'));
        self::assertNull(CaptureSource::card('default'));
    }

    public function testReadsTheSourcesAndTheSelectedOne(): void
    {
        $calls = [];
        $sources = new CaptureSource(static function (array $arguments) use (&$calls): string {
            $calls[] = $arguments;

            return \sprintf(self::CGET, 1);
        });

        self::assertSame(['sources' => ['Internal Mic', 'Headset Mic', 'Front Mic'], 'source' => 'Headset Mic'], $sources->get('plughw:CARD=PCH,DEV=0'));
        self::assertSame([['-c', 'PCH', 'cget', 'name=Capture Source']], $calls);
    }

    public function testNoSourcesWithoutACardOrTheControl(): void
    {
        $failing = new CaptureSource(static fn (array $arguments): ?string => null);

        self::assertSame(['sources' => [], 'source' => null], $failing->get('plughw:CARD=UMC1820,DEV=0'));
        self::assertSame(['sources' => [], 'source' => null], $failing->get('default'));
    }

    public function testSelectsAnExistingSource(): void
    {
        $selected = 0;
        $sources = new CaptureSource(static function (array $arguments) use (&$selected): string {
            if ('cset' === $arguments[2]) {
                $selected = array_search($arguments[4], ['Internal Mic', 'Headset Mic', 'Front Mic'], true);
            }

            return \sprintf(self::CGET, $selected);
        });

        self::assertSame('Front Mic', $sources->set('plughw:CARD=PCH,DEV=0', 'Front Mic')['source']);
    }

    public function testRefusesASourceTheCardLacks(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new CaptureSource(static fn (array $arguments): string => \sprintf(self::CGET, 0)))->set('plughw:CARD=PCH,DEV=0', 'Line In');
    }
}
