<?php

namespace App\Tests\Controller;

use App\Bridge\BridgeClient;
use App\Measurement\Playback;
use App\Measurement\TestTone;
use App\Protocol\Commands;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\Crew;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class MeasuringControllerTest extends WebTestCase
{
    private BridgeProcess $bridge;
    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->bridge = new BridgeProcess();
        $_SERVER['SDWA5_DSP_BRIDGE_SOCKET'] = $_ENV['SDWA5_DSP_BRIDGE_SOCKET'] = $this->bridge->socket;
        $this->browser = Crew::login(self::createClient());
    }

    protected function tearDown(): void
    {
        $this->bridge->stop();
        unset($_SERVER['SDWA5_DSP_BRIDGE_SOCKET'], $_ENV['SDWA5_DSP_BRIDGE_SOCKET']);
        parent::tearDown();
    }

    public function testRestoresAMeasurementThatWasCutOff(): void
    {
        self::assertNull($this->call('GET', '/api/measuring')['restore']);

        $client = new BridgeClient($this->bridge->socket);
        $client->request('write', ['frames' => [Playback::hex(Commands::mute(8, true)), Playback::hex(Commands::testTone(TestTone::PINK, 0))]]);
        file_put_contents(Playback::restoreFile($this->bridge->socket), json_encode([
            'time' => '2026-12-17T14:00:00+01:00',
            'frames' => [Playback::hex(Commands::testTone(TestTone::ANALOG, 0)), Playback::hex(Commands::mute(8, false))],
            'riders' => [],
        ], \JSON_THROW_ON_ERROR));

        self::assertSame('2026-12-17T14:00:00+01:00', $this->call('GET', '/api/measuring')['restore']);
        self::assertStringContainsString('Another measurement', $this->call('POST', '/api/measuring/restore', ['time' => '2026-12-17T13:00:00+01:00'], 409)['error']);
        self::assertSame(['restored' => true], $this->call('POST', '/api/measuring/restore', ['time' => '2026-12-17T14:00:00+01:00']));

        $state = $client->request('state');
        self::assertIsArray($state);
        self::assertFalse($state['outputs'][0]['mute']);
        self::assertSame(TestTone::ANALOG, $state['tone_mode']);
        self::assertNull($this->call('GET', '/api/measuring')['restore']);
        self::assertSame(['restored' => false], $this->call('POST', '/api/measuring/restore', ['time' => '']));
        $this->call('POST', '/api/measuring/restore', [], 400);
    }

    public function testRestoreSaysWhyItFailed(): void
    {
        $file = Playback::restoreFile($this->bridge->socket);
        file_put_contents($file, '{"frames": ["zz"], "riders": []}');

        self::assertStringContainsString('not hex', $this->call('POST', '/api/measuring/restore', ['time' => ''], 500)['error']);
        self::assertFileExists($file);
    }

    /**
     * @param array<string, string> $body
     *
     * @return array<mixed>
     */
    private function call(string $method, string $uri, array $body = [], int $status = 200): array
    {
        $this->browser->request($method, $uri, server: ['HTTP_X_SDWA5_DSP' => '1'], content: (string) json_encode($body));
        $response = $this->browser->getResponse();
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);

        return $data;
    }
}
