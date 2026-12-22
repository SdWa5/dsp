<?php

namespace App\Tests\Event;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Dcx\Dcx;
use App\Dcx\DcxException;
use App\Dcx\DcxFile;
use App\Event\ShowPair;
use App\Measurement\FileLock;
use App\Measurement\Playback;
use App\Model\Device;
use App\Preset\MatrixPreset;
use App\Preset\PresetLibrary;
use App\Tests\Dcx\FakePort;
use App\Tests\Dcx\FieldState;
use App\Tests\Support\BridgeProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ShowPairTest extends TestCase
{
    private static ?BridgeProcess $process = null;
    private BridgeClient $bridge;
    private string $directory;
    private ShowPair $pair;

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
        $this->directory = sys_get_temp_dir().'/show-pair-'.bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->directory);
        $this->pair = new ShowPair(new MatrixPreset($this->directory.'/backups'), new PresetLibrary($this->directory));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_values(array_diff(scandir($this->directory) ?: [], ['.', '..', 'backups']));
    }

    public function testSavesBothDevicesOnce(): void
    {
        $dcx = new Dcx(new FakePort(FieldState::state()));

        $saved = $this->pair->save($this->bridge, $dcx, '2026-12-19-club');

        self::assertSame(['2026-12-19-club.bin', '2026-12-19-club.dcx.json'], $this->files());
        $dump = (string) file_get_contents($this->directory.'/2026-12-19-club.bin');
        self::assertTrue(Device::isDump($dump));
        self::assertSame(['file' => '2026-12-19-club.bin', 'sha256' => hash('sha256', $dump)], $saved['matrix']);
        self::assertSame(['file' => '2026-12-19-club.dcx.json', 'sha256' => FieldState::state()->hash()], $saved['dcx']);
        self::assertSame(FieldState::state()->hash(), DcxFile::load($this->directory.'/2026-12-19-club.dcx.json')->hash());

        try {
            $this->pair->save($this->bridge, $dcx, '2026-12-19-club');
            self::fail('Expected a refusal.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('exists already', $e->getMessage());
        }
        self::assertSame($dump, file_get_contents($this->directory.'/2026-12-19-club.bin'));
    }

    public function testASilentDcxLeavesNoHalfPair(): void
    {
        $port = new FakePort(FieldState::state());
        $port->dropDumps = 100;
        try {
            $this->pair->save($this->bridge, new Dcx($port), '2026-12-19-club');
            self::fail('Expected an error.');
        } catch (DcxException) {
            self::assertSame([], $this->files());
        }
    }

    public function testARunningTakeRefusesTheSave(): void
    {
        $lock = FileLock::acquire(Playback::lockPath($this->bridge->socketPath()), 'busy');
        try {
            $this->pair->save($this->bridge, new Dcx(new FakePort(FieldState::state())), '2026-12-19-club');
            self::fail('Expected a refusal.');
        } catch (BridgeException $e) {
            self::assertSame(409, $e->getCode());
        } finally {
            fclose($lock);
        }
        self::assertSame([], $this->files());
    }
}
