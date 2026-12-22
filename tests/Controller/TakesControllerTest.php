<?php

namespace App\Tests\Controller;

use App\Bridge\BridgeClient;
use App\Measurement\FileLock;
use App\Measurement\Playback;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\Crew;
use App\Tests\Support\FakeRecorderFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class TakesControllerTest extends WebTestCase
{
    private const BODY = ['set' => 'tops-before', 'outputs' => 'out5,out6', 'mics' => [1], 'reference_input' => 2, 'reference_output' => 'out7', 'device' => 'default', 'seconds' => 2, 'time' => '18:05'];

    private static ?BridgeProcess $bridge = null;
    private KernelBrowser $browser;
    /** @var array<string, string> */
    private array $paths;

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
        $this->paths = [];
        foreach (['measurements_dir', 'event_file', 'calibration_dir', 'countdown_dir'] as $name) {
            $path = self::getContainer()->getParameter('sdwa5_dsp.'.$name);
            self::assertIsString($path);
            self::assertStringContainsString('-test', $path);
            $this->paths[$name] = $path;
        }
        $files = new Filesystem();
        $files->remove($this->paths);
        $files->dumpFile($this->paths['calibration_dir'].'/match-in1.txt', "20 1.0\n20000 1.0\n");
        // No countdown before the takes of the tests
        $files->dumpFile($this->paths['countdown_dir'].'/settings.json', '{"lead": 0, "end": false}');
    }

    protected function tearDown(): void
    {
        FakeRecorderFactory::$probe = null;
        (new Filesystem())->remove($this->paths);
        parent::tearDown();
    }

    /**
     * @param array<mixed>|null $body null reads
     *
     * @return array<mixed>
     */
    private function api(string $path, ?array $body = null, int $status = 200): array
    {
        $this->browser->request(null === $body ? 'GET' : 'POST', '/api/event'.$path, server: ['HTTP_X_SDWA5_DSP' => '1', 'CONTENT_TYPE' => 'application/json'], content: null === $body ? null : (string) json_encode($body));
        $answer = (string) $this->browser->getResponse()->getContent();
        self::assertResponseStatusCodeSame($status, $answer);

        return (array) json_decode($answer, true);
    }

    public function testASetIsTakenLoggedAndFlagged(): void
    {
        self::assertSame([], $this->api('/takes')['sets']);
        $this->api('/takes', self::BODY, 409);
        $this->api('/open', ['slug' => '2026-12-19-club']);

        $answer = $this->api('/takes', ['cal' => ['1' => 'match-in1.txt'], 'note' => 'doors closed', 'amp' => 'open'] + self::BODY);

        self::assertTrue($answer['set']['agreement']['accepted']);
        self::assertArrayNotHasKey('log_error', $answer);
        $directory = $this->paths['measurements_dir'].'/2026-12-19-club';
        $take = (array) json_decode((string) file_get_contents($directory.'/tops-before-r1.json'), true);
        self::assertSame($this->paths['calibration_dir'].'/match-in1.txt', $take['channels']['1']['calibration']);
        $context = (array) json_decode((string) file_get_contents($directory.'/tops-before-r3.context.json'), true);
        self::assertSame('2026-12-19-club', $context['event']);
        self::assertArrayHasKey('spots', $context);
        self::assertArrayHasKey('tuning_session', $context);
        self::assertArrayHasKey('error', $context['dcx']);
        $listed = $this->api('/takes');
        self::assertEquals([$answer['set']], $listed['sets']);
        self::assertSame(['match-in1.txt'], $listed['calibrations']);
        self::assertSame('default', $listed['devices'][0]['id']);

        self::assertSame('bad', $this->api('/takes/flag', ['set' => 'tops-before', 'flag' => 'bad', 'note' => 'truck', 'time' => '18:09'])['set']['flag']);
        self::assertSame([
            ['time' => '18:05', 'step' => 'Takes', 'note' => 'tops-before, Out5,Out6 at -20 dB, 3 × 2 s: accepted; doors closed'],
            ['time' => '18:09', 'step' => 'Takes', 'note' => 'tops-before: flagged bad; truck'],
        ], $this->api('')['rows']);
    }

    public function testWrongRequestsTakeNothing(): void
    {
        FakeRecorderFactory::$probe = static function (): void { self::fail('Recorded.'); };
        $this->api('/open', ['slug' => '2026-12-19-club']);
        foreach ([
            'A set records 300 s at most.' => ['seconds' => 101],
            'Fewer than 3 takes need a reason.' => ['repeats' => 2],
            'Name one mic at least.' => ['mics' => []],
            '"cal" names files of files/calibration/ by input.' => ['cal' => ['1' => '../../.env']],
            '"trim" must be a number.' => ['trim' => '-20'],
        ] as $message => $body) {
            self::assertSame($message, $this->api('/takes', $body + self::BODY, 400)['error']);
        }
        $this->api('/takes', ['trim' => 3] + self::BODY, 400);
        $this->api('/takes', ['outputs' => 'in1'] + self::BODY, 400);
        $this->api('/takes', ['set' => '../x'] + self::BODY, 400);
        $this->api('/takes/flag', ['set' => 'none', 'flag' => 'bad'], 400);
        self::assertSame([], $this->api('')['rows']);
    }

    public function testARunningTakeRefusesASet(): void
    {
        \assert(null !== self::$bridge);
        $this->api('/open', ['slug' => '2026-12-19-club']);
        $lock = FileLock::acquire(Playback::lockPath((new BridgeClient(self::$bridge->socket))->socketPath()), 'busy');
        try {
            $this->api('/takes', self::BODY, 409);
        } finally {
            fclose($lock);
        }
        self::assertSame([], $this->api('/takes')['sets']);
    }
}
