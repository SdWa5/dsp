<?php

namespace App\Tests\Tuning;

use App\Measurement\TransferFunction;
use App\Tests\Support\Signals;
use App\Tuning\Live;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class LiveTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sdwa5-dsp-live-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testEventsCountOnAcrossTakesAndPageBySeq(): void
    {
        $path = $this->dir.'/live.ndjson';
        $live = new Live($path, 0.0);
        $live->begin('align', 2);
        (new Filesystem())->mkdir($this->dir);
        $wav = $this->dir.'/take.wav';
        $noise = Signals::pinkNoise(48000, 3);
        file_put_contents($wav, Signals::wav([$noise, $noise], 24));
        $live->tick($wav, 1, 2, 'Out1', 0, 1.0, 6.0);
        $live->end();

        $first = Live::read($path, 0);
        self::assertSame(3, $first['seq']);
        self::assertSame(['start', 'record', 'done'], array_column($first['events'], 'phase'));
        $record = $first['events'][1];
        self::assertSame('Out1', $record['shot']);
        self::assertCount(\count($record['spectrum']['freqs']), $record['spectrum']['mic']);
        self::assertSame($record['spectrum']['mic'], $record['spectrum']['ref']);

        // A new take drops the old events and keeps counting, also from a new instance
        $next = new Live($path, 0.0);
        $next->begin('verify', 1);
        $next->tick($wav, 1, 2, 'Out1', 0, 1.0, 6.0);
        $next->end('arecord failed');
        $second = Live::read($path, 3);
        self::assertSame([4, 5, 6], array_column($second['events'], 'seq'));
        self::assertSame(['start', 'record', 'error'], array_column($second['events'], 'phase'));
        self::assertSame('arecord failed', $second['events'][2]['message']);
        self::assertSame([], Live::read($path, 6)['events']);

        // A take that fails before it measured writes nothing
        $refused = new Live($path, 0.0);
        $refused->begin('verify', 1);
        $refused->end('busy');
        self::assertSame(Live::read($path, 0), ['seq' => 6, 'events' => $second['events']]);
        self::assertSame(['seq' => 0, 'events' => []], Live::read($this->dir.'/missing.ndjson', 0));
    }

    public function testARefusedTakeLeavesTheRunningOneAlone(): void
    {
        $path = $this->dir.'/live.ndjson';
        $x = Signals::pinkNoise(3 * 65536, 5);
        $transfer = (new TransferFunction())->analyse($x, array_map(static fn (float $v): float => $v / 2, $x), 48000);

        $running = new Live($path);
        $running->begin('align', 2);
        $running->shot('Out1', 0, $transfer);
        // A second take, e.g. from another tab, that the measurement lock refuses
        $refused = new Live($path);
        $refused->begin('align', 2);
        $refused->end('busy');
        $running->shot('Out2', 1, $transfer);
        $running->end();

        $events = Live::read($path, 0)['events'];
        self::assertSame(['start', 'shot', 'shot', 'done'], array_column($events, 'phase'));
        self::assertSame([1, 2, 3, 4], array_column($events, 'seq'));
    }

    public function testAShotCarriesItsResponse(): void
    {
        $path = $this->dir.'/live.ndjson';
        $live = new Live($path);
        $live->begin('check', 1);
        $x = Signals::pinkNoise(3 * 65536, 5);
        $live->shot('Out1', 0, (new TransferFunction())->analyse($x, array_map(static fn (float $v): float => $v / 2, $x), 48000));

        $shot = Live::read($path, 0)['events'][1];
        self::assertSame('shot', $shot['phase']);
        $mid = array_search(1000.0, array_map(static fn (float $f): float => round($f, -2), $shot['response']['freqs']), true);
        self::assertIsInt($mid);
        self::assertEqualsWithDelta(-6.02, $shot['response']['db'][$mid], 0.05);
        self::assertGreaterThan(0.99, $shot['response']['coherence'][$mid]);
    }
}
