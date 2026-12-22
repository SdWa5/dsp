<?php

namespace App\Tests\Controller;

use App\AppVersion;
use App\Bridge\BridgeClient;
use App\Controller\DcxController;
use App\Dcx\DcxFile;
use App\Dcx\DcxPort;
use App\Dcx\DcxSheet;
use App\Dcx\DcxWriter;
use App\Dcx\Frame;
use App\Event\EventStore;
use App\Measurement\FileLock;
use App\Measurement\Playback;
use App\Preset\PresetLibrary;
use App\Tests\Dcx\DcxSheetTest;
use App\Tests\Dcx\FakePort;
use App\Tests\Dcx\FieldState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class DcxControllerTest extends TestCase
{
    private string $directory;
    private FakePort $port;
    private EventStore $events;
    private DcxController $controller;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/dcx-controller-'.bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->directory.'/presets');
        $this->port = new FakePort(FieldState::state());
        $this->events = new EventStore($this->directory.'/events', $this->directory.'/event.json', new AppVersion(__DIR__.'/../../composer.json'));
        $this->controller = new DcxController(
            new BridgeClient($this->socket()),
            new DcxWriter($this->directory.'/dcx'),
            new PresetLibrary($this->directory.'/presets'),
            $this->events,
            new DcxPort(fn (string $device): FakePort => $this->port),
        );
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    private function socket(): string
    {
        return $this->directory.'/bridge.sock';
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<mixed>
     */
    private function post(string $action, array $body, int $status = 200): array
    {
        $request = Request::create('/api/dcx/'.$action, 'POST', content: (string) json_encode($body));

        return self::data(match ($action) {
            'preview' => $this->controller->preview($request),
            'write' => $this->controller->write($request),
            default => $this->controller->save($request),
        }, $status);
    }

    /**
     * @return array<mixed>
     */
    private static function data(JsonResponse $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return (array) json_decode((string) $response->getContent(), true);
    }

    public function testReadsTheStateWithoutWriting(): void
    {
        $data = self::data($this->controller->read());

        self::assertSame(FieldState::state()->hash(), $data['sha256']);
        self::assertSame('but24', $data['state']['outputs'][1]['highpass_filter']);
        self::assertSame([], $this->port->sent(Frame::DIRECT));
    }

    public function testSendsTheSheetOfARealReadback(): void
    {
        $state = DcxFile::load(DcxSheetTest::LINKS);
        $this->port->state = $state;

        $data = self::data($this->controller->read());

        self::assertSame($state->hash(), $data['sha256']);
        self::assertSame(DcxSheet::of($state->toArray()), $data['sheet']);
        self::assertSame('Left Hi', $data['sheet']['outputs'][1]['name']);
        self::assertSame('off × 1', DcxSheet::summary($data['sheet']['outputs'][1]['eq']));
        self::assertSame([], $this->port->sent(Frame::DIRECT));
    }

    public function testNoAnswerIsAConflict(): void
    {
        $this->port->dropDumps = 100;

        self::assertStringContainsString('No stable readback', self::data($this->controller->read(), 409)['error']);
    }

    public function testAPreviewWritesNothing(): void
    {
        $data = $this->post('preview', ['values' => ['out1.gain=-3']]);

        self::assertSame(FieldState::state()->hash(), $data['sha256']);
        self::assertSame(['out1.gain'], array_column($data['changes'], 'path'));
        self::assertSame([], $this->port->sent(Frame::DIRECT));
        self::assertSame(['presets' => [], 'backups' => []], self::data($this->controller->files()));
    }

    public function testWritesReadsBackAndTheBackupLeadsBack(): void
    {
        $body = ['values' => ['out1.gain=-3']];
        $written = $this->post('write', $body + ['sha256' => $this->post('preview', $body)['sha256']]);

        self::assertSame(-3.0, $this->port->state->value(5, 2));
        self::assertSame($this->port->state->hash(), $written['sha256']);
        self::assertSame(DcxSheet::of($this->port->state->toArray()), $written['sheet']);
        self::assertSame([$written['backup']], self::data($this->controller->files())['backups']);

        $body = ['backup' => $written['backup']];
        $this->post('write', $body + ['sha256' => $this->post('preview', $body)['sha256']]);
        self::assertSame(FieldState::state()->hash(), $this->port->state->hash());
    }

    public function testAWriteIsLoggedInTheOpenEvent(): void
    {
        $this->events->open('2026-12-19-club');
        $body = ['values' => ['out1.gain=-3'], 'sha256' => FieldState::state()->hash()];
        $written = $this->post('write', $body + ['time' => '18:05']);

        self::assertArrayNotHasKey('log_error', $written);
        self::assertSame([[
            'time' => '18:05',
            'step' => 'DCX',
            'note' => \sprintf('1 value(s), sha256 %s, undo %s', substr($written['sha256'], 0, 8), $written['backup']),
        ]], $this->events->rows());
    }

    public function testALogThatFailsLeavesTheWriteDone(): void
    {
        $this->events->open('2026-12-19-club');
        $body = ['values' => ['out1.gain=-3'], 'sha256' => FieldState::state()->hash()];

        self::assertStringContainsString('"time"', $this->post('write', $body + ['time' => 'now'])['log_error']);
        self::assertSame(-3.0, $this->port->state->value(5, 2));
        self::assertSame([], $this->events->rows());
    }

    public function testAChangeSinceThePreviewIsRefused(): void
    {
        $body = ['values' => ['out1.gain=-3']];
        $sha256 = $this->post('preview', $body)['sha256'];
        $this->port->state = $this->port->state->with(6, 2, 100);

        $data = $this->post('write', $body + ['sha256' => $sha256], 409);

        self::assertSame('The DCX2496 changed since the preview. Preview again.', $data['error']);
        self::assertArrayNotHasKey('backup', $data);
        self::assertSame([], $this->port->sent(Frame::DIRECT));
    }

    public function testARunningTakeRefusesTheWrite(): void
    {
        $body = ['values' => ['out1.gain=-3']];
        $sha256 = $this->post('preview', $body)['sha256'];
        $lock = FileLock::acquire(Playback::lockPath($this->socket()), 'busy');
        try {
            self::assertStringContainsString('Another measurement', $this->post('write', $body + ['sha256' => $sha256], 409)['error']);
        } finally {
            fclose($lock);
        }
        self::assertSame([], $this->port->sent(Frame::DIRECT));
    }

    public function testAFailedWriteNamesTheBackupAndTheMute(): void
    {
        $this->port->ignored = ['5:2'];
        $body = ['values' => ['out1.gain=-3']];

        $data = $this->post('write', $body + ['sha256' => $this->post('preview', $body)['sha256']], 409);

        self::assertStringContainsString('did not take every write', $data['error']);
        self::assertStringContainsString('stay muted until a write succeeds', $data['error']);
        self::assertSame([$data['backup']], self::data($this->controller->files())['backups']);
    }

    public function testAPresetOfAnotherPortNeedsTheCheckbox(): void
    {
        (new Filesystem())->copy(__DIR__.'/../../files/presets/2026-12-18-hall-tuned.dcx.json', $this->directory.'/presets/hall.dcx.json');

        self::assertStringContainsString('File from another port', $this->post('preview', ['preset' => 'hall'], 400)['error']);
        self::assertNotSame([], $this->post('preview', ['preset' => 'hall', 'any_target' => true])['changes']);
    }

    /**
     * @param array<mixed> $body
     */
    #[DataProvider('wrongBodies')]
    public function testAWrongRequestIsRefused(array $body): void
    {
        self::assertArrayHasKey('error', $this->post('preview', $body, 400));
        self::assertSame([], $this->port->sent(Frame::DIRECT));
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function wrongBodies(): iterable
    {
        yield 'nothing named' => [[]];
        yield 'two sources' => [['preset' => 'a', 'values' => ['out1.gain=-3']]];
        yield 'unknown preset' => [['preset' => 'missing']];
        yield 'a path as preset' => [['preset' => '../presets/hall']];
        yield 'a path as backup' => [['backup' => '../before.json']];
        yield 'unknown path' => [['values' => ['out7.gain=1']]];
        yield 'values as text' => [['values' => 'out1.gain=-3']];
        yield 'a value that is no text' => [['values' => [['out1.gain=-3']]]];
    }

    public function testSavesAPresetOnce(): void
    {
        self::assertSame(['name' => 'show', 'sha256' => FieldState::state()->hash()], $this->post('save', ['name' => 'show']));
        self::assertSame(FieldState::state()->hash(), DcxFile::load($this->directory.'/presets/show.dcx.json')->hash());
        self::assertSame(['show'], self::data($this->controller->files())['presets']);

        self::assertStringContainsString('exists already', $this->post('save', ['name' => 'show'], 400)['error']);
        $this->post('save', ['name' => '../show'], 400);
    }
}
