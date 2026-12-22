<?php

namespace App\Tests\Measurement;

use App\Measurement\MicMatch;
use App\Measurement\MicMatchSet;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MicMatchSetTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/mic-match-set-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /**
     * @param array<string, float> $db of mic 2, mic 1 reads -40 dB everywhere
     *
     * @return array<string, mixed>
     */
    private static function take(array $db, ?string $calibration = null): array
    {
        $bands = static fn (array $levels): array => array_map(static fn (string $label, float $hz): array => ['hz' => $hz, 'label' => $label, 'db' => $levels[$label] ?? -40.0], ['50Hz', '1kHz', '10kHz'], [50.0, 1000.0, 10000.0]);

        return ['reference_input' => 6, 'channels' => [
            '1' => ['calibration' => null, 'bands' => $bands([])],
            '2' => ['calibration' => $calibration, 'bands' => $bands($db)],
            '6' => ['calibration' => null, 'bands' => $bands([])],
        ]];
    }

    public function testOneDecibelPassesAndMoreDoesNot(): void
    {
        $good = MicMatchSet::agreement([self::take(['1kHz' => -38.0]), self::take(['1kHz' => -39.0]), self::take(['1kHz' => -38.5])], 1);
        self::assertSame([2], array_keys($good));
        self::assertSame([1.0, '1kHz', true, null], [$good[2]['spread'], $good[2]['band'], $good[2]['accepted'], $good[2]['problem']]);
        self::assertSame([0.0, 2.0, 0.0], array_column($good[2]['points'], 'db'));

        $bad = MicMatchSet::agreement([self::take([]), self::take(['50Hz' => -41.2])], 1);
        self::assertSame([1.2, '50Hz', false], [$bad[2]['spread'], $bad[2]['band'], $bad[2]['accepted']]);
    }

    public function testABandThatATakeLacksDoesNotCountButIsNamed(): void
    {
        $rows = MicMatchSet::agreement([self::take([]), self::take(['50Hz' => -200.0])], 1);

        self::assertTrue($rows[2]['accepted']);
        self::assertSame(['50Hz'], $rows[2]['left_out']);
    }

    public function testACorrectedMicIsNotAccepted(): void
    {
        $rows = MicMatchSet::agreement([self::take([]), self::take([], 'old.txt')], 1);

        self::assertFalse($rows[2]['accepted']);
        self::assertStringContainsString('already corrects input 2', (string) $rows[2]['problem']);
    }

    public function testTheFilesAreReadOnlyAndNeverOverwritten(): void
    {
        $take = static fn (float $db): array => ['source' => 'take.json', 'curves' => MicMatch::curves(self::take(['1kHz' => $db]), 1)];

        $files = MicMatchSet::save(['match-r1' => $take(-38.0), 'match-r2' => $take(-39.0)], 1, 'calibration', $this->directory.'/');

        self::assertSame(['match-r1' => [2 => 'calibration/match-r1-in2.txt'], 'match-r2' => [2 => 'calibration/match-r2-in2.txt']], $files);
        $file = $this->directory.'/calibration/match-r1-in2.txt';
        self::assertSame(0o444, fileperms($file) & 0o777);
        $content = (string) file_get_contents($file);
        self::assertStringContainsString("* Use with sdwa5-dsp:measure --cal=2:calibration/match-r1-in2.txt\n50.0 0.00\n1000.0 2.00\n", $content);

        try {
            MicMatchSet::save(['match-r3' => $take(-30.0), 'match-r1' => $take(-30.0)], 1, 'calibration', $this->directory.'/');
            self::fail('Overwrote a calibration file.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('calibration/match-r1-in2.txt exists already', $e->getMessage());
        }
        self::assertSame($content, file_get_contents($file));
        self::assertFileDoesNotExist($this->directory.'/calibration/match-r3-in2.txt');
    }
}
