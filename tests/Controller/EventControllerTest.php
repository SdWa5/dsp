<?php

namespace App\Tests\Controller;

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
}
