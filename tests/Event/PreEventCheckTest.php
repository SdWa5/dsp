<?php

namespace App\Tests\Event;

use App\AppVersion;
use App\Bridge\BridgeClient;
use App\Dcx\Dcx;
use App\Dcx\DcxFile;
use App\Dcx\DcxWriter;
use App\Event\PreEventCheck;
use App\Measurement\FileLock;
use App\Measurement\Playback;
use App\Preset\MatrixPreset;
use App\Preset\PresetLibrary;
use App\Protocol\Channel;
use App\Protocol\Commands;
use App\Tests\Dcx\FakePort;
use App\Tests\Dcx\FieldState;
use App\Tests\Support\BridgeProcess;
use App\Tuning\Settle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The check against the simulated 8x8 behind a bridge process and a simulated DCX2496.
 */
final class PreEventCheckTest extends TestCase
{
    private const ACTIVE = ['active', 'active', 'active'];

    private static ?BridgeProcess $process = null;
    private BridgeClient $bridge;
    private Dcx $dcx;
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
        $this->dcx = new Dcx(new FakePort(FieldState::state()));
        $this->directory = sys_get_temp_dir().'/pre-event-'.bin2hex(random_bytes(4));
        $files = new Filesystem();
        $files->dumpFile($this->directory.'/composer.json', '{"version": "1.2.3"}');
        $files->dumpFile($this->directory.'/presets/show.bin', $this->preset()->read($this->bridge));
        DcxFile::save(FieldState::state(), $this->dcx, $this->directory.'/presets/show.dcx.json');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove([$this->directory, Playback::restoreFile($this->bridge->socketPath())]);
    }

    private function preset(): MatrixPreset
    {
        return new MatrixPreset($this->directory.'/backups');
    }

    /**
     * @param list<string>|null $services
     *
     * @return array<string, array{key: string, ok: bool|null, text: string}> by key
     */
    private function check(?array $services = self::ACTIVE, ?string $version = '1.2.3', ?int $offset = 0, ?BridgeClient $bridge = null): array
    {
        $check = new PreEventCheck(new AppVersion($this->directory.'/composer.json'), $this->preset(), new PresetLibrary($this->directory.'/presets'), static fn (): ?array => $services);

        return array_column($check->run($bridge ?? $this->bridge, $this->dcx, 'show', 'show', $version, null === $offset ? null : time() + $offset), null, 'key');
    }

    /**
     * @param array<string, array{key: string, ok: bool|null, text: string}> $lines
     *
     * @return array<string, bool|null>
     */
    private static function marks(array $lines): array
    {
        return array_map(static fn (array $line): ?bool => $line['ok'], $lines);
    }

    private function write(string ...$frames): void
    {
        $this->bridge->request('write', ['frames' => $frames]);
        Settle::wait($this->bridge);
    }

    public function testEverythingInOrder(): void
    {
        $lines = $this->check();

        self::assertSame(['version' => true, 'take' => true, 'restore' => true, 'matrix' => true, 'dcx' => true, 'slot' => null, 'services' => true, 'clock' => true], self::marks($lines));
        self::assertMatchesRegularExpression('/^(F00|U\d\d)\b.* is loaded\.$/', $lines['slot']['text']);
        self::assertSame('passed', PreEventCheck::summary(array_values($lines)));
        self::assertDirectoryDoesNotExist($this->directory.'/backups');
    }

    public function testWhatNobodyCanTellIsUnknown(): void
    {
        $lines = $this->check(services: null, version: null, offset: null);

        self::assertSame(['version' => null, 'services' => null, 'clock' => null], array_intersect_key(self::marks($lines), ['version' => 1, 'services' => 1, 'clock' => 1]));
        self::assertSame('Version 1.2.3 runs.', $lines['version']['text']);
        self::assertSame('passed', PreEventCheck::summary(array_values($lines)));
    }

    public function testVersionServicesAndClockFail(): void
    {
        $lines = $this->check(services: ['active', 'failed', 'active'], version: '1.2.4', offset: 7 * 3600 + 54 * 60);

        self::assertFalse($lines['version']['ok']);
        self::assertFalse($lines['services']['ok']);
        self::assertStringContainsString('php8.4-fpm failed', $lines['services']['text']);
        self::assertFalse($lines['clock']['ok']);
        self::assertMatchesRegularExpression('/is 7 h 5[34] min behind\. Log times come from the browser\./', $lines['clock']['text']);
        self::assertSame('failed: version, services, clock', PreEventCheck::summary(array_values($lines)));
    }

    public function testChangedDevicesFail(): void
    {
        $gain = $this->bridge->request('state')['outputs'][4]['gain'] ?? null;
        self::assertIsInt($gain);
        $this->write(Playback::hex(Commands::gain(Channel::output(5), $gain - 1)));
        $this->dcx->write((new DcxWriter($this->directory.'/dcx'))->values($this->dcx, ['out1.gain=-3'])->changes);
        try {
            $lines = $this->check();
        } finally {
            $this->write(Playback::hex(Commands::gain(Channel::output(5), $gain)));
        }

        self::assertFalse($lines['matrix']['ok']);
        self::assertSame('The 8x8 differs from show: outputs.4.gain', $lines['matrix']['text']);
        self::assertFalse($lines['dcx']['ok']);
        self::assertSame('The DCX2496 differs from show.', $lines['dcx']['text']);
    }

    public function testAnotherToneFrequencyPasses(): void
    {
        $file = $this->directory.'/presets/show.bin';
        $dump = (string) file_get_contents($file);
        $dump[1264] = \chr(\ord($dump[1264]) ^ 0x01);
        file_put_contents($file, $dump);

        self::assertTrue($this->check()['matrix']['ok']);
    }

    public function testARunningTakeIsNoCutOffOne(): void
    {
        file_put_contents(Playback::restoreFile($this->bridge->socketPath()), '{}');
        $lock = FileLock::acquire(Playback::lockPath($this->bridge->socketPath()), 'busy');
        try {
            $marks = self::marks($this->check());
        } finally {
            fclose($lock);
        }

        self::assertFalse($marks['take']);
        self::assertNull($marks['restore']);
        self::assertNull($marks['matrix']);
        self::assertTrue($marks['dcx']);
    }

    public function testACutOffTakeFails(): void
    {
        file_put_contents(Playback::restoreFile($this->bridge->socketPath()), '{}');
        $marks = self::marks($this->check());

        self::assertTrue($marks['take']);
        self::assertFalse($marks['restore']);
    }

    public function testDevicesThatDoNotAnswerStopNoOtherLine(): void
    {
        $this->dcx = new Dcx(new FakePort(FieldState::state(), id: 5));
        $lines = $this->check(bridge: new BridgeClient($this->directory.'/none.sock'));

        self::assertFalse($lines['matrix']['ok']);
        self::assertFalse($lines['dcx']['ok']);
        self::assertNull($lines['slot']['ok']);
        self::assertTrue($lines['services']['ok']);
        self::assertTrue($lines['clock']['ok']);
    }

    public function testAnUnknownPresetIsRefused(): void
    {
        $check = new PreEventCheck(new AppVersion($this->directory.'/composer.json'), $this->preset(), new PresetLibrary($this->directory.'/presets'));

        $this->expectException(\InvalidArgumentException::class);
        $check->run($this->bridge, $this->dcx, '../show', 'show', null, null);
    }
}
