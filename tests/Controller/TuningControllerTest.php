<?php

namespace App\Tests\Controller;

use App\Bridge\BridgeClient;
use App\Measurement\Playback;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\Crew;
use App\Tests\Support\FakeDuplex;
use App\Tests\Support\ScriptedBridge;
use App\Tests\Support\TuningBase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The tuning wizard's API against a bridge process on the simulated device, with FakeDuplex as the room: Out2
 * arrives 12.5 samples after Out1 and inverted.
 */
final class TuningControllerTest extends WebTestCase
{
    private static ?BridgeProcess $bridge = null;
    private KernelBrowser $browser;
    private string $directory;

    public static function setUpBeforeClass(): void
    {
        self::$bridge = new BridgeProcess();
    }

    public static function tearDownAfterClass(): void
    {
        self::$bridge?->stop();
        self::$bridge = null;
        unset($_SERVER['SDWA5_DSP_BRIDGE_SOCKET'], $_ENV['SDWA5_DSP_BRIDGE_SOCKET']);
    }

    protected function setUp(): void
    {
        \assert(null !== self::$bridge);
        $_SERVER['SDWA5_DSP_BRIDGE_SOCKET'] = $_ENV['SDWA5_DSP_BRIDGE_SOCKET'] = self::$bridge->socket;
        $this->browser = Crew::login(self::createClient());
        $directory = self::getContainer()->getParameter('sdwa5_dsp.tuning_dir');
        self::assertIsString($directory);
        $this->directory = $directory;
        (new Filesystem())->remove($this->directory);
        TuningBase::apply(new BridgeClient(self::$bridge->socket));
        FakeDuplex::reset();
        FakeDuplex::$signs = [2 => -1];
    }

    protected function tearDown(): void
    {
        FakeDuplex::reset();
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /**
     * @param array<mixed>|null $body
     *
     * @return array<mixed>
     */
    private function call(string $method, string $uri, ?array $body = null, int $status = 200): array
    {
        $this->browser->request($method, $uri, server: ['HTTP_X_SDWA5_DSP' => '1'], content: null === $body ? '' : (string) json_encode($body));
        $response = $this->browser->getResponse();
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);

        return $data;
    }

    private function start(): void
    {
        $this->call('POST', '/api/tuning/start', [
            'rig' => ['rig' => 'laptop', 'seed' => 1, 'map' => ['out1' => 1, 'out2' => 2]],
            'groups' => ['low' => 'out1', 'high' => 'out2'],
        ]);
    }

    public function testChecksAlignsAppliesVerifiesAndReverts(): void
    {
        $index = $this->call('GET', '/api/tuning');
        self::assertNull($index['session']);
        self::assertSame(['laptop', 'device'], $index['rigs']);
        $seq = $index['live'];
        self::assertIsInt($seq);

        $this->start();
        $rows = $this->call('POST', '/api/tuning/check')['rows'];
        self::assertSame(['Out1', 'Out2'], array_column($rows, 'output'));

        $live = $this->call('GET', '/api/tuning/live?since='.$seq);
        self::assertSame(['start', 'record', 'shot', 'shot', 'done'], array_column($live['events'], 'phase'));
        self::assertSame('check', $live['events'][0]['step']);
        self::assertSame([], $this->call('GET', '/api/tuning/live?since='.$live['seq'])['events']);

        self::assertEquals(['low' => ['Out1' => 0.0], 'high' => ['Out2' => 0.0]], $this->call('GET', '/api/tuning/gains')['gains']);

        $proposal = $this->call('POST', '/api/tuning/propose/align', ['a' => 'low', 'b' => 'high'])['proposal'];
        self::assertContains('outputs.1.phase', array_column($proposal['changes'], 'path'));
        self::assertArrayHasKey('predicted', $proposal['curves']);

        $applied = $this->call('POST', '/api/tuning/apply', ['step' => 'align']);
        self::assertNotEmpty($applied['session']['touched']);
        self::assertSame('The session changed settings. Revert it first.', $this->call('POST', '/api/tuning/discard', status: 409)['error']);

        $verify = $this->call('POST', '/api/tuning/verify', ['step' => 'align'])['verify'];
        self::assertLessThan(1.0, $verify['max']);
        self::assertArrayHasKey('pass', $verify);

        self::assertNotEmpty($this->call('POST', '/api/tuning/revert')['reverted']);
        self::assertNull($this->call('POST', '/api/tuning/discard')['session']);
        self::assertNull($this->call('GET', '/api/tuning')['session']);
    }

    public function testEditsAProposal(): void
    {
        $this->start();
        $proposal = $this->call('POST', '/api/tuning/propose/align', ['a' => 'low', 'b' => 'high'])['proposal'];
        $delays = array_values(array_filter($proposal['changes'], static fn (array $change): bool => \is_int($change['after'])));
        self::assertNotSame([], $delays);
        ['path' => $path, 'before' => $before, 'after' => $after] = $delays[0];

        $edited = $this->call('POST', '/api/tuning/edit', ['step' => 'align', 'values' => [$path => $after + 1]])['proposal'];
        self::assertContains(['path' => $path, 'before' => $before, 'after' => $after + 1], $edited['changes']);
        self::assertSame([$path], $edited['edited']);
        $this->call('POST', '/api/tuning/edit', ['step' => 'align', 'values' => [$path => 'x']], 400);

        $this->call('POST', '/api/tuning/apply', ['step' => 'align']);
        self::assertStringContainsString('applied already', $this->call('POST', '/api/tuning/edit', ['step' => 'align', 'values' => new \stdClass()], 409)['error']);
        $this->call('POST', '/api/tuning/revert');
    }

    public function testATakeWhileAnotherMeasurementRunsIs409(): void
    {
        $bridge = self::$bridge;
        \assert(null !== $bridge);
        $this->start();
        $lock = fopen(Playback::lockPath($bridge->socket), 'c');
        self::assertNotFalse($lock);
        flock($lock, \LOCK_EX);
        try {
            $seq = $this->call('GET', '/api/tuning/live?since=0')['seq'];
            $this->call('POST', '/api/tuning/propose/align', ['a' => 'low', 'b' => 'high'], 409);
            // The refused take never measured, so the events of the running one stay as they are
            self::assertSame([], $this->call('GET', '/api/tuning/live?since='.$seq)['events']);
        } finally {
            flock($lock, \LOCK_UN);
            fclose($lock);
        }
    }

    public function testATakeCountsDownAsTheStoredSettingsSay(): void
    {
        $this->start();
        $directory = self::getContainer()->getParameter('sdwa5_dsp.countdown_dir');
        self::assertIsString($directory);
        (new Filesystem())->dumpFile($directory.'/settings.json', '{"lead": "soon"}');
        try {
            // A request that takes nothing never reads the countdown settings
            $this->call('GET', '/api/tuning/gains');
            self::assertStringContainsString('Save the settings again in the editor', $this->call('POST', '/api/tuning/check', [], 500)['error'] ?? '');

            (new Filesystem())->dumpFile($directory.'/settings.json', '{"lead": 1, "outputs": "out3", "trim": -40, "end": true}');
            $before = (new BridgeClient((string) self::$bridge?->socket))->request('state');
            $this->call('POST', '/api/tuning/check', []);
            self::assertSame($before, (new BridgeClient((string) self::$bridge?->socket))->request('state'));
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    public function testStartsWithSeveralMicsAndChecksEach(): void
    {
        $this->call('POST', '/api/tuning/start', ['rig' => ['rig' => 'laptop', 'mic_channels' => [1, 0]], 'groups' => ['low' => 'out1']], 400);
        $session = $this->call('POST', '/api/tuning/start', [
            'rig' => ['rig' => 'laptop', 'seed' => 1, 'mic_channels' => [1, 2], 'map' => ['out1' => 1, 'out2' => 2]],
            'groups' => ['low' => 'out1', 'high' => 'out2'],
        ])['session'];
        self::assertSame([1, 2], $session['rig']['mic_channels']);

        $check = $this->call('POST', '/api/tuning/check', []);

        self::assertCount(2, $check['rows']);
        self::assertSame('input 2', $check['mics'][0]['mic']);
        self::assertCount(2, $check['mics'][0]['rows']);
        self::assertArrayHasKey('Out2', $check['spread']);
    }

    public function testListsTheFilesOfTheSetupForm(): void
    {
        $paths = [];
        foreach (['calibration_dir', 'measurements_dir', 'event_file'] as $name) {
            $path = self::getContainer()->getParameter('sdwa5_dsp.'.$name);
            self::assertIsString($path);
            self::assertStringContainsString('-test', $path);
            $paths[$name] = $path;
        }
        $files = new Filesystem();
        $files->remove($paths);
        try {
            $files->dumpFile($paths['calibration_dir'].'/old.txt', "100 0\n");
            touch($paths['calibration_dir'].'/old.txt', time() - 60);
            $files->dumpFile($paths['calibration_dir'].'/2026-12-22-club-match-r1-in2.txt', "100 0\n");
            $index = $this->call('GET', '/api/tuning');
            self::assertSame([null, []], [$index['event'], $index['targets']]);

            $this->call('POST', '/api/event/open', ['slug' => '2026-12-22-club']);
            $target = $paths['measurements_dir'].'/2026-12-22-club/target-hall.txt';
            $files->dumpFile($target, "100 0\n");

            $index = $this->call('GET', '/api/tuning');
            self::assertSame('2026-12-22-club', $index['event']);
            self::assertSame(['2026-12-22-club-match-r1-in2.txt', 'old.txt'], array_column($index['calibrations'], 'name'));
            self::assertSame([['name' => 'target-hall.txt', 'path' => $target]], $index['targets']);
        } finally {
            $files->remove($paths);
        }
    }

    public function testTakesFurtherDspsAsOnTheConsole(): void
    {
        \assert(null !== self::$bridge);
        $body = static fn (string $dsp): array => ['rig' => ['rig' => 'device', 'dsps' => [$dsp]], 'groups' => ['low' => 'out1', 'high' => 'dsp2:out2']];

        self::assertStringContainsString('--dsp takes', $this->call('POST', '/api/tuning/start', $body('nonsense'), 400)['error']);

        $session = $this->call('POST', '/api/tuning/start', $body(self::$bridge->socket.',8'))['session'];
        self::assertSame([['socket' => self::$bridge->socket, 'reference_input' => 8, 'reference_output' => 'out7']], $session['rig']['dsps']);
        self::assertSame([25], $session['groups']['high']);
    }

    public function testExpectedSidesAndRunsReachTheSteps(): void
    {
        $this->start();
        self::assertCount(2, $this->call('POST', '/api/tuning/check', ['expect' => ['Out1' => 'low', 'Out2' => 'high']])['rows']);
        $this->call('POST', '/api/tuning/check', ['expect' => ['Out1' => 'middle']], 400);

        $proposal = $this->call('POST', '/api/tuning/propose/align', ['a' => 'low', 'b' => 'high', 'runs' => 2, 'from' => 500, 'to' => 2000])['proposal'];
        self::assertCount(2, $proposal['runs']);
    }

    public function testSetsValuesAndKeepsTheSession(): void
    {
        $values = ['values' => ['outputs.0.gain' => 270, 'outputs.1.gain' => 270]];
        self::assertStringContainsString('No tuning session', $this->call('POST', '/api/tuning/set', $values, 409)['error']);
        $this->start();
        $this->call('POST', '/api/tuning/set', ['values' => []], 400);
        $this->call('POST', '/api/tuning/set', ['values' => ['outputs.0.gain' => 'loud']], 400);
        $this->call('POST', '/api/tuning/set', $values + ['session' => 'other'], 409);

        $set = $this->call('POST', '/api/tuning/set', $values);
        self::assertSame(['path' => 'outputs.0.gain', 'before' => 280, 'after' => 270, 'now' => 270], $set['changes'][0]);
        self::assertSame(['outputs.0.gain', 'outputs.1.gain'], $set['session']['touched']);

        $this->call('POST', '/api/tuning/discard', [], 409);
        $this->call('POST', '/api/tuning/keep', ['session' => 'other'], 409);
        $kept = $this->call('POST', '/api/tuning/keep', ['session' => $set['session']['id']]);
        self::assertSame(['kept' => 'session-'.$set['session']['id'].'.json', 'backup' => $set['session']['backup'], 'session' => null], $kept);
        self::assertNull($this->call('GET', '/api/tuning')['session']);
    }

    public function testNamesTheSettingsTheDeviceDidNotTake(): void
    {
        $this->start();
        \assert(null !== self::$bridge);
        $state = (new BridgeClient(self::$bridge->socket))->request('state');
        self::assertIsArray($state);
        // It accepts every write and keeps its state
        $deaf = new ScriptedBridge(state: $state);
        $_SERVER['SDWA5_DSP_BRIDGE_SOCKET'] = $_ENV['SDWA5_DSP_BRIDGE_SOCKET'] = $deaf->socket;
        try {
            $error = $this->call('POST', '/api/tuning/set', ['values' => ['outputs.0.gain' => 270]], 502)['error'];
        } finally {
            $deaf->stop();
        }

        self::assertSame('Not on the device: outputs.0.gain.', $error);
    }

    public function testRefusesAPositiveTrim(): void
    {
        $this->call('POST', '/api/tuning/start', ['rig' => ['rig' => 'device', 'trim' => 6], 'groups' => ['low' => 'out1']], 400);
    }

    public function testRejectsBadRequests(): void
    {
        $this->call('POST', '/api/tuning/check', status: 400);
        $this->call('POST', '/api/tuning/start', ['groups' => ['low' => 'out1']], 400);
        $this->call('POST', '/api/tuning/start', ['rig' => ['rig' => 'laptop'], 'groups' => []], 400);
        $this->call('POST', '/api/tuning/start', ['rig' => ['rig' => 'van'], 'groups' => ['low' => 'out1']], 400);
        $this->call('POST', '/api/tuning/start', ['rig' => ['rig' => 'laptop'], 'groups' => ['low' => 'out1'], 'bands' => [4, 4, 4]], 400);
        $this->start();
        $this->call('POST', '/api/tuning/propose/dance', status: 400);
        $this->call('POST', '/api/tuning/propose/align', ['a' => 'low'], 400);
        $this->call('POST', '/api/tuning/propose/align', ['a' => 'low', 'b' => 'high', 'runs' => 'many'], 400);
        $this->call('POST', '/api/tuning/propose/align', ['a' => 'low', 'b' => 'high', 'runs' => '99999999999999999999'], 400);
        $this->call('POST', '/api/tuning/propose/align', ['a' => 'low', 'b' => 'high', 'from' => 'low'], 400);
        $this->call('POST', '/api/tuning/propose/align', ['a' => 'low', 'b' => 'high', 'from' => 40], 400);
        $this->call('POST', '/api/tuning/propose/phase', ['a' => 'low', 'b' => 'high', 'from' => 40, 'to' => 60], 400);
        $this->call('POST', '/api/tuning/apply', ['step' => 'align'], 500);
        $this->call('GET', '/api/tuning/live?since=x', status: 400);
    }
}
