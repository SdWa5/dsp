<?php

namespace App\Tests\Controller;

use App\AppVersion;
use App\Bridge\BridgeClient;
use App\Controller\PresetController;
use App\Event\EventStore;
use App\Measurement\FileLock;
use App\Measurement\Playback;
use App\Preset\MatrixPreset;
use App\Preset\PresetLibrary;
use App\Tests\Support\BridgeProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class PresetControllerTest extends TestCase
{
    private static ?BridgeProcess $process = null;
    private string $directory;
    private EventStore $events;
    private PresetController $controller;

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
        $this->directory = sys_get_temp_dir().'/preset-controller-'.bin2hex(random_bytes(4));
        (new Filesystem())->copy(__DIR__.'/../../files/presets/2026-12-18-hall-tuned.bin', $this->directory.'/presets/hall.bin');
        $this->events = new EventStore($this->directory.'/events', $this->directory.'/event.json', new AppVersion(__DIR__.'/../../composer.json'));
        $this->controller = new PresetController(
            new BridgeClient(self::socket()),
            new MatrixPreset($this->directory.'/backups'),
            new PresetLibrary($this->directory.'/presets'),
            $this->events,
        );
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    private static function socket(): string
    {
        \assert(null !== self::$process);

        return self::$process->socket;
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<mixed>
     */
    private function post(string $action, array $body, int $status = 200): array
    {
        $request = Request::create('/api/presets/'.$action, 'POST', content: (string) json_encode($body));

        return self::data('apply' === $action ? $this->controller->apply($request) : $this->controller->preview($request), $status);
    }

    /**
     * @return array<mixed>
     */
    private static function data(JsonResponse $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return (array) json_decode((string) $response->getContent(), true);
    }

    public function testComparesAppliesLogsAndLeadsBack(): void
    {
        $this->events->open('2026-12-19-club');
        self::assertSame(['matrix' => ['hall'], 'dcx' => [], 'backups' => []], self::data($this->controller->files()));
        self::assertNotSame([], $this->post('preview', ['preset' => 'hall'])['differences']);

        $applied = $this->post('apply', ['preset' => 'hall', 'time' => '18:05']);

        self::assertSame([], $applied['differences']);
        self::assertArrayNotHasKey('log_error', $applied);
        self::assertSame([$applied['backup']], self::data($this->controller->files())['backups']);
        self::assertSame([['time' => '18:05', 'step' => '8x8', 'note' => 'hall written, 0 difference(s) left, undo '.$applied['backup']]], $this->events->rows());
        self::assertSame([], $this->post('preview', ['preset' => 'hall'])['differences']);

        self::assertSame([], $this->post('apply', ['backup' => $applied['backup']])['differences']);
        self::assertCount(1, $this->events->rows());
    }

    public function testDownloadsAListedFile(): void
    {
        $response = $this->controller->file('hall.bin');

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame($this->directory.'/presets/hall.bin', $response->getFile()->getPathname());
        self::assertSame('attachment; filename=hall.bin', $response->headers->get('Content-Disposition'));
    }

    #[DataProvider('unlistedFiles')]
    public function testAnyOtherNameIsNotFound(string $name): void
    {
        $response = $this->controller->file($name);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::data($response, 404);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unlistedFiles(): iterable
    {
        yield 'unknown' => ['other.bin'];
        yield 'no suffix' => ['hall'];
        yield 'other suffix' => ['hall.dcx.json'];
        yield 'a path' => ['../presets/hall.bin'];
    }

    public function testARunningTakeRefusesTheWrite(): void
    {
        $lock = FileLock::acquire(Playback::lockPath(self::socket()), 'busy');
        try {
            $data = $this->post('apply', ['preset' => 'hall'], 409);
        } finally {
            fclose($lock);
        }
        self::assertArrayNotHasKey('backup', $data);
    }

    /**
     * @param array<mixed> $body
     */
    #[DataProvider('wrongBodies')]
    public function testAWrongRequestIsRefused(array $body): void
    {
        self::assertArrayHasKey('error', $this->post('preview', $body, 400));
        self::assertArrayHasKey('error', $this->post('apply', $body, 400));
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function wrongBodies(): iterable
    {
        yield 'nothing named' => [[]];
        yield 'two sources' => [['preset' => 'hall', 'backup' => 'before-1.bin']];
        yield 'unknown preset' => [['preset' => 'missing']];
        yield 'a path as preset' => [['preset' => '../presets/hall']];
        yield 'a path as backup' => [['backup' => '../presets/hall.bin']];
        yield 'a list as name' => [['preset' => ['hall']]];
    }
}
