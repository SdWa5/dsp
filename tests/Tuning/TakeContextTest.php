<?php

namespace App\Tests\Tuning;

use App\Tuning\SessionContext;
use App\Tuning\TakeContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class TakeContextTest extends TestCase
{
    private const JOURNAL = <<<'TXT'
        2026-12-11T06:54:44+01:00 stefan-notebook thermal-log[1591]: pkg_c=69.0 fan1_rpm=4800 fan2_rpm=5000 limit=- ac=1
        2026-12-11T06:54:54+01:00 stefan-notebook thermal-log[1591]: pkg_c=89.0 fan1_rpm=6614 fan2_rpm=7024 limit=thermal ac=1
        2026-12-11T06:56:04+01:00 stefan-notebook thermal-log[1591]: pkg_c=50.0 fan1_rpm=3000 fan2_rpm=3000 limit=- ac=1
        2026-12-11T06:54:50+01:00 stefan-notebook systemd[1]: Started thermal-log.service
        TXT;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/take-context-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    public function testThermalKeepsTheSamplesAroundTheSpan(): void
    {
        $to = (int) strtotime('2026-12-11T06:55:00+01:00');
        $samples = TakeContext::thermal(self::JOURNAL, $to - 10, $to);

        self::assertCount(2, $samples);
        self::assertSame(6614.0, $samples[1]['fan1_rpm']);
        self::assertSame('thermal', $samples[1]['limit']);
    }

    public function testSummaryAveragesFansAndFlagsThrottling(): void
    {
        $to = (int) strtotime('2026-12-11T06:55:00+01:00');
        $summary = TakeContext::summary(TakeContext::thermal(self::JOURNAL, $to - 10, $to));

        self::assertEqualsWithDelta((4800 + 5000 + 6614 + 7024) / 4, $summary['fan_rpm'], 1e-9);
        self::assertSame(89.0, $summary['pkg_c_max']);
        self::assertTrue($summary['throttled']);
        self::assertSame(['fan_rpm' => null, 'pkg_c_max' => null, 'throttled' => false], TakeContext::summary([]));
    }

    public function testWindowUsesTheRecordingLengthOrTheFallback(): void
    {
        $take = ['time' => '2026-12-11T06:55:00+01:00', 'files' => ['recording' => 'a.wav']];
        $to = (int) strtotime($take['time']);
        self::assertSame(['from' => $to - TakeContext::FALLBACK_SECONDS, 'to' => $to, 'length' => 'assumed'], TakeContext::window($take, $this->dir));

        // 2.5 s of 48 kHz mono 16 bit
        $bytes = 2 * 48000 * 5 / 2;
        file_put_contents($this->dir.'/a.wav', 'RIFF'.pack('V', 36 + $bytes).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 48000, 96000, 2, 16).'data'.pack('V', $bytes).str_repeat("\0", (int) $bytes));
        self::assertEqualsWithDelta(2.5, TakeContext::wavSeconds($this->dir.'/a.wav'), 1e-9);
        self::assertSame(['from' => $to - 3, 'to' => $to, 'length' => 'recording'], TakeContext::window($take, $this->dir));
        $measure = ['time' => $take['time'], 'wav' => '/home/board/a.wav'];
        self::assertSame(['from' => $to - 3, 'to' => $to, 'length' => 'recording'], TakeContext::window($measure, $this->dir));
        self::assertNull(TakeContext::window([], $this->dir));
    }

    public function testMergeKeepsEarlierValues(): void
    {
        $json = $this->dir.'/t.json';
        self::assertSame($this->dir.'/t.context.json', TakeContext::path($json));
        TakeContext::merge($json, ['note' => 'alone', 'amp' => 'rotel=-10dB']);
        TakeContext::merge($json, ['note' => 'two people']);

        self::assertSame(['note' => 'two people', 'amp' => 'rotel=-10dB'], json_decode((string) file_get_contents(TakeContext::path($json)), true));
    }

    public function testSnapshotReadsCoretempAndLoad(): void
    {
        mkdir($this->dir.'/sys/class/hwmon/hwmon5', recursive: true);
        mkdir($this->dir.'/proc');
        file_put_contents($this->dir.'/sys/class/hwmon/hwmon5/name', "coretemp\n");
        file_put_contents($this->dir.'/sys/class/hwmon/hwmon5/temp1_input', "71000\n");
        file_put_contents($this->dir.'/proc/loadavg', "0.86 0.87 0.81 1/3705 2353\n");
        $snapshot = TakeContext::snapshot($this->dir);
        foreach (['sys/class/hwmon/hwmon5/name', 'sys/class/hwmon/hwmon5/temp1_input', 'proc/loadavg'] as $file) {
            unlink($this->dir.'/'.$file);
        }
        foreach (['sys/class/hwmon/hwmon5', 'sys/class/hwmon', 'sys/class', 'sys', 'proc'] as $sub) {
            rmdir($this->dir.'/'.$sub);
        }

        self::assertSame(71.0, $snapshot['pkg_c']);
        self::assertSame(0.86, $snapshot['load1']);
    }

    public function testSnapshotReadsTheThermalZoneWithoutCoretemp(): void
    {
        $root = $this->dir.'/zone';
        $files = new Filesystem();
        $files->dumpFile($root.'/sys/class/thermal/thermal_zone0/temp', "54300\n");
        try {
            self::assertSame(54.3, TakeContext::snapshot($root)['pkg_c']);
        } finally {
            $files->remove($root);
        }
    }

    public function testSectionFlagsFansOffTheMedian(): void
    {
        $context = static fn (string $to, float $fan, bool $throttled = false): array => ['span' => ['to' => $to], 'thermal_summary' => ['fan_rpm' => $fan, 'pkg_c_max' => 70.0, 'throttled' => $throttled]];
        $section = SessionContext::section([
            'b' => $context('2026-12-11T07:00:00+01:00', 6800.0),
            'a' => $context('2026-12-11T06:00:00+01:00', 4800.0),
            'c' => $context('2026-12-11T08:00:00+01:00', 4900.0, true),
            'd' => $context('2026-12-11T09:00:00+01:00', 4850.0) + ['note' => 'alone'],
        ]);

        self::assertSame('2 of 4 takes with changed context', $section['result']);
        self::assertSame('a: 2026-12-11T06:00, fans 4800 RPM, pkg max 70 °C', $section['list'][0]);
        self::assertStringEndsWith('— changed', $section['list'][1]);
        self::assertStringEndsWith('alone', $section['list'][3]);
        self::assertNotNull(SessionContext::section([])['note']);
    }
}
