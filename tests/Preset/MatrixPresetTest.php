<?php

namespace App\Tests\Preset;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Measurement\FileLock;
use App\Measurement\Playback;
use App\Preset\MatrixPreset;
use App\Protocol\Channel;
use App\Protocol\Commands;
use App\Tests\Support\BridgeProcess;
use App\Tuning\Settle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Writes a tracked preset to the simulated device through a bridge process.
 */
final class MatrixPresetTest extends TestCase
{
    private const HALL = __DIR__.'/../../files/presets/2026-12-18-hall-tuned.bin';

    private static ?BridgeProcess $process = null;
    private BridgeClient $bridge;
    private MatrixPreset $preset;
    private string $directory;

    public static function setUpBeforeClass(): void
    {
        self::$process = new BridgeProcess();
    }

    public static function tearDownAfterClass(): void
    {
        self::$process?->stop();
        self::$process = null;
    }

    protected function setUp(): void
    {
        \assert(null !== self::$process);
        $this->bridge = new BridgeClient(self::$process->socket);
        $this->directory = sys_get_temp_dir().'/matrix-preset-'.bin2hex(random_bytes(4));
        $this->preset = new MatrixPreset($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove([$this->directory, Playback::restoreFile($this->bridge->socketPath())]);
    }

    private static function hall(): string
    {
        return (string) file_get_contents(self::HALL);
    }

    /** Lowers Out5 by one step behind the preset's back. */
    private function changeOut5(): void
    {
        $gain = $this->bridge->request('state')['outputs'][4]['gain'] ?? null;
        self::assertIsInt($gain);
        $this->bridge->request('write', ['frames' => [Playback::hex(Commands::gain(Channel::output(5), $gain - 1))]]);
        Settle::wait($this->bridge);
    }

    public function testAppliesAPresetAndItsBackupLeadsBack(): void
    {
        $before = $this->preset->read($this->bridge);
        self::assertNotSame([], $this->preset->compare($this->bridge, self::hall()));

        $applied = $this->preset->apply($this->bridge, self::hall());

        self::assertSame([], $applied['differences']);
        self::assertStringEqualsFile($applied['backup'], $before);
        self::assertSame([basename($applied['backup'])], $this->preset->backups());
        self::assertSame($applied['backup'], $this->preset->backupPath(basename($applied['backup'])));
        self::assertSame([], $this->preset->compare($this->bridge, self::hall()));

        self::assertSame([], $this->preset->apply($this->bridge, $before)['differences']);
        self::assertCount(2, $this->preset->backups());
    }

    public function testNamesAChangedSetting(): void
    {
        $this->preset->apply($this->bridge, self::hall());
        $this->changeOut5();

        self::assertSame(['outputs.4.gain'], $this->preset->compare($this->bridge, self::hall()));
    }

    public function testHeaderAndToneAreNoDifference(): void
    {
        $other = self::hall();
        foreach ([0, 5, 15, 1262, 1264, 1268] as $offset) {
            $other[$offset] = \chr(\ord($other[$offset]) ^ 0x01);
        }

        self::assertSame([], MatrixPreset::differences(self::hall(), $other));
    }

    public function testAByteWithoutASettingIsNamedByItsOffset(): void
    {
        $unnamed = null;
        for ($offset = 1230; $offset < \strlen(self::hall()); ++$offset) {
            $other = self::hall();
            $other[$offset] = \chr(\ord($other[$offset]) ^ 0x01);
            if (['byte '.$offset] === MatrixPreset::differences(self::hall(), $other)) {
                $unnamed = $offset;
                break;
            }
        }

        self::assertNotNull($unnamed, 'No byte of the footer lacks a setting');
    }

    public function testNothingIsWrittenWhileADeviceWaitsToBePutBack(): void
    {
        file_put_contents(Playback::restoreFile($this->bridge->socketPath()), '{}');

        try {
            $this->preset->apply($this->bridge, self::hall());
            self::fail('Applied over a pending restore');
        } catch (BridgeException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame([], $this->preset->backups());
        }
    }

    public function testARunningTakeRefusesBoth(): void
    {
        $lock = FileLock::acquire(Playback::lockPath($this->bridge->socketPath()), 'busy');
        try {
            foreach ([$this->preset->compare(...), $this->preset->apply(...)] as $call) {
                try {
                    $call($this->bridge, self::hall());
                    self::fail('Ran beside a take');
                } catch (BridgeException $e) {
                    self::assertSame(409, $e->getCode());
                }
            }
        } finally {
            fclose($lock);
        }
        self::assertSame([], $this->preset->backups());
    }

    public function testOnlyAListedBackupHasAPath(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->preset->backupPath('../before-1.bin');
    }

    public function testAnotherFileIsNoDump(): void
    {
        $this->expectException(\LengthException::class);
        $this->preset->apply($this->bridge, 'short');
    }
}
