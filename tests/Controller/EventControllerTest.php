<?php

namespace App\Tests\Controller;

use App\Tests\Support\BridgeProcess;
use App\Tests\Support\Crew;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class EventControllerTest extends WebTestCase
{
    private KernelBrowser $browser;
    /** @var list<string> */
    private array $paths;

    protected function setUp(): void
    {
        $this->browser = Crew::login(self::createClient());
        $this->paths = [];
        foreach (['measurements_dir', 'event_file'] as $name) {
            $path = self::getContainer()->getParameter('sdwa5_dsp.'.$name);
            self::assertIsString($path);
            self::assertStringContainsString('-test', $path);
            $this->paths[] = $path;
        }
        (new Filesystem())->remove($this->paths);
    }

    protected function tearDown(): void
    {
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

    public function testAnEvening(): void
    {
        self::assertSame(['current' => null, 'sessions' => [], 'rows' => [], 'spots' => null], $this->api(''));
        self::assertSame('Open an event first.', $this->api('/log', ['time' => '18:05', 'step' => '1', 'note' => 'x'], 409)['error']);

        $opened = $this->api('/open', ['slug' => '2026-12-19-club']);
        self::assertSame('2026-12-19-club', $opened['current']);
        self::assertSame(['2026-12-19-club'], $opened['sessions']);

        self::assertSame([['time' => '18:05', 'step' => '1', 'note' => 'doors']], $this->api('/log', ['time' => '18:05', 'step' => '1', 'note' => 'doors'])['rows']);

        $spots = ['temperature_c' => 21.5, 'inputs' => [
            '1' => ['mic' => 'M1', 'spot' => 'P1', 'distance_cm' => 500, 'height_cm' => 160],
            '2' => ['mic' => 'M2', 'spot' => 'P2', 'distance_cm' => null, 'height_cm' => null],
        ]];
        $data = $this->api('/spots', ['time' => '18:10'] + $spots);
        self::assertEquals($spots, $data['spots']);
        self::assertSame(['time' => '18:10', 'step' => 'Distances', 'note' => 'IN1 M1 P1: 500 cm, height 160 cm; IN2 M2 P2: ? cm, height ? cm; air 21.5 °C'], $data['rows'][1]);
        self::assertSame($data, $this->api(''));
    }

    public function testHoldsTheArrivalsAgainstTheTapedDistances(): void
    {
        $this->api('/arrivals', ['set' => 'top-l'], 409);
        $this->api('/open', ['slug' => '2026-12-19-club']);
        $this->api('/arrivals', ['set' => 'top-l'], 400);
        $channels = array_map(static fn (int $onset): array => ['transfer' => ['onset' => $onset]], [1 => 1182, 2 => 1081]);
        foreach (['top-l' => ['Out5', 'Out7'], 'subs' => ['Out3', 'Out4', 'Out7']] as $set => $played) {
            (new Filesystem())->dumpFile($this->paths[0].'/2026-12-19-club/'.$set.'-r1.json', (string) json_encode(['played' => $played, 'reference' => 'Out7', 'channels' => $channels]));
        }
        self::assertStringContainsString('at least two mics', $this->api('/arrivals', ['set' => 'top-l'], 400)['error']);

        $spot = ['mic' => 'M', 'spot' => 'P', 'height_cm' => 160];
        $this->api('/spots', ['time' => '18:10', 'temperature_c' => 20, 'inputs' => ['1' => ['distance_cm' => 516] + $spot, '2' => ['distance_cm' => 444] + $spot]]);
        self::assertStringContainsString('plays no top', $this->api('/arrivals', ['set' => 'subs'], 400)['error']);
        $result = $this->api('/arrivals', ['set' => 'top-l']);

        self::assertTrue($result['ok']);
        self::assertSame([1, 2], array_keys($result['mics']));
        self::assertEqualsWithDelta(9.6, $result['offset_ms'], 0.05);
    }

    public function testAPairNeedsAnEventAndTheDcx(): void
    {
        $presets = self::getContainer()->getParameter('sdwa5_dsp.presets_dir');
        self::assertIsString($presets);
        $former = getenv('SDWA5_DSP_DCX_PORT');
        putenv('SDWA5_DSP_DCX_PORT=/dev/no-dcx');
        $bridge = new BridgeProcess();
        $socket = $_SERVER['SDWA5_DSP_BRIDGE_SOCKET'] ?? null;
        $_SERVER['SDWA5_DSP_BRIDGE_SOCKET'] = $_ENV['SDWA5_DSP_BRIDGE_SOCKET'] = $bridge->socket;
        try {
            $this->api('/pair', ['time' => '23:05'], 409);
            $this->api('/open', ['slug' => '2026-12-19-club']);
            $this->api('/pair', ['time' => '23:05', 'suffix' => '../x'], 400);
            self::assertStringContainsString('/dev/no-dcx', $this->api('/pair', ['time' => '23:05'], 409)['error']);
        } finally {
            $bridge->stop();
            unset($_SERVER['SDWA5_DSP_BRIDGE_SOCKET'], $_ENV['SDWA5_DSP_BRIDGE_SOCKET']);
            if (null !== $socket) {
                $_SERVER['SDWA5_DSP_BRIDGE_SOCKET'] = $_ENV['SDWA5_DSP_BRIDGE_SOCKET'] = $socket;
            }
            putenv(false === $former ? 'SDWA5_DSP_DCX_PORT' : 'SDWA5_DSP_DCX_PORT='.$former);
        }
        self::assertSame([], glob($presets.'/2026-12-19-club*'));
        self::assertSame([], $this->api('')['rows']);
    }

    public function testWrongRequests(): void
    {
        $this->api('/open', ['slug' => '../x'], 400);
        $this->api('/open', ['slug' => ['2026-12-19-club']], 400);
        $this->api('/open', ['slug' => '2026-12-19-club']);
        $this->api('/log', ['time' => '25:00', 'step' => '1', 'note' => 'x'], 400);
        $this->api('/spots', ['time' => '18:10', 'temperature_c' => 99, 'inputs' => []], 400);
        // A wrong time is refused before the places change
        $this->api('/spots', ['time' => 'now', 'temperature_c' => 10, 'inputs' => []], 400);
        self::assertSame([], $this->api('')['rows']);
        self::assertEquals(20, $this->api('')['spots']['temperature_c']);
    }

    public function testTheCheckAnswersEveryLineAndLogsItsResult(): void
    {
        $presets = self::getContainer()->getParameter('sdwa5_dsp.presets_dir');
        self::assertIsString($presets);
        self::assertStringContainsString('-test', $presets);
        $name = 'check-'.bin2hex(random_bytes(4));
        $files = new Filesystem();
        foreach (['.bin', '.dcx.json'] as $suffix) {
            $files->copy(__DIR__.'/../../files/presets/2026-12-18-hall-tuned'.$suffix, $presets.'/'.$name.$suffix);
        }
        $former = getenv('SDWA5_DSP_DCX_PORT');
        putenv('SDWA5_DSP_DCX_PORT=/dev/no-dcx');
        try {
            $this->api('/open', ['slug' => '2026-12-19-club']);
            $body = ['matrix' => $name, 'dcx' => $name, 'version' => '0.0.1', 'time' => time(), 'clock' => '18:05'];
            $lines = array_column($this->api('/check', $body)['lines'], 'ok', 'key');

            self::assertSame(['version', 'take', 'restore', 'matrix', 'dcx', 'slot', 'services', 'clock'], array_keys($lines));
            self::assertFalse($lines['version']);
            self::assertFalse($lines['dcx']);
            self::assertTrue($lines['clock']);
            $failed = implode(', ', array_keys($lines, false, true));
            self::assertSame([['time' => '18:05', 'step' => 'Check', 'note' => 'failed: '.$failed]], $this->api('')['rows']);

            $this->api('/check', ['matrix' => '../'.$name] + $body, 400);
            $this->api('/check', ['time' => '18:05'] + $body, 400);
        } finally {
            putenv(false === $former ? 'SDWA5_DSP_DCX_PORT' : 'SDWA5_DSP_DCX_PORT='.$former);
            $files->remove([$presets.'/'.$name.'.bin', $presets.'/'.$name.'.dcx.json']);
        }
    }
}
