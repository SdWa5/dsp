<?php

namespace App\Tests\Controller;

use App\Bridge\BridgeClient;
use App\Countdown\CountdownState;
use App\Measurement\Playback;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\Crew;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CountdownControllerTest extends WebTestCase
{
    private BridgeProcess $bridge;
    private KernelBrowser $browser;
    private string $directory;

    protected function setUp(): void
    {
        $this->bridge = new BridgeProcess();
        $_SERVER['SDWA5_DSP_BRIDGE_SOCKET'] = $_ENV['SDWA5_DSP_BRIDGE_SOCKET'] = $this->bridge->socket;
        $this->browser = Crew::login(self::createClient());
        $directory = self::getContainer()->getParameter('sdwa5_dsp.countdown_dir');
        self::assertIsString($directory);
        $this->directory = $directory;
        (new Filesystem())->remove($this->directory);
    }

    protected function tearDown(): void
    {
        $this->bridge->stop();
        (new Filesystem())->remove($this->directory);
        unset($_SERVER['SDWA5_DSP_BRIDGE_SOCKET'], $_ENV['SDWA5_DSP_BRIDGE_SOCKET']);
        parent::tearDown();
    }

    public function testShowsTheDefaultsAndStoresWhatIsSent(): void
    {
        $data = $this->call('GET', '/api/countdown');
        self::assertSame(0, $data['settings']['lead']);
        self::assertSame([15, 8, 4, 2, 1], $data['defaults']['gaps']);
        self::assertIsBool($data['speech']);

        $saved = $this->call('POST', '/api/countdown', ['lead' => 30, 'gaps' => [10, 5, 1], 'outputs' => 'out1, out2', 'end' => true]);

        self::assertSame(30, $saved['settings']['lead']);
        self::assertSame('out1,out2', $saved['settings']['outputs']);
        self::assertSame($saved['settings'], $this->call('GET', '/api/countdown')['settings']);
        self::assertFileExists($this->directory.'/settings.json');
    }

    public function testABadSettingIs400AndKeepsTheStoredOnes(): void
    {
        $this->call('POST', '/api/countdown', ['lead' => 20]);

        self::assertStringContainsString('The chime trim takes -60 to 0 dB', $this->call('POST', '/api/countdown', ['lead' => 30, 'trim' => 6], 400)['error']);
        self::assertStringContainsString('JSON object', $this->call('POST', '/api/countdown', [1, 2], 400)['error']);
        self::assertSame(20, $this->call('GET', '/api/countdown')['settings']['lead']);
    }

    public function testTheTestPlaysOnThePaAndPutsTheDeviceBack(): void
    {
        $client = new BridgeClient($this->bridge->socket);
        $before = $client->request('state');
        $this->call('POST', '/api/countdown', ['gaps' => [1], 'outputs' => 'out3', 'trim' => -40, 'end' => true]);

        $data = $this->call('POST', '/api/countdown/test');

        self::assertTrue($data['played']);
        self::assertSame('Test countdown of 1 s on the PA, Sine Wave 1kHz on Out3 at -40 dB.', $data['log'][0] ?? null);
        self::assertSame($before, $client->request('state'));
        self::assertFileDoesNotExist(Playback::restoreFile($this->bridge->socket));
    }

    public function testTheTestIs409WhileAnotherMeasurementRuns(): void
    {
        $lock = fopen(Playback::lockPath($this->bridge->socket), 'c');
        self::assertNotFalse($lock);
        flock($lock, \LOCK_EX);
        try {
            // The state light's lock probe or the lock itself, whichever sees it first
            self::assertMatchesRegularExpression('/A recording runs|Another measurement is running/', $this->call('POST', '/api/countdown/test', [], 409)['error']);
        } finally {
            fclose($lock);
        }
    }

    public function testTheOverlaysCancelReachesTheRunningCountdownOnly(): void
    {
        self::assertStringContainsString('"id"', $this->call('POST', '/api/countdown/cancel', [], 400)['error']);
        self::assertFalse($this->call('POST', '/api/countdown/cancel', ['id' => 'abc'])['cancelled'], 'nothing runs');

        $state = new CountdownState($this->directory);
        $id = $state->begin('take-1', 30, ['visual' => true, 'size' => 'huge', 'vibrate' => true]);
        $countdown = $this->call('GET', '/api/measuring')['countdown'];
        self::assertSame([$id, 'take-1', 'countdown', 'huge'], [$countdown['id'], $countdown['name'], $countdown['phase'], $countdown['size']]);

        self::assertFalse($this->call('POST', '/api/countdown/cancel', ['id' => 'another'])['cancelled']);
        self::assertTrue($this->call('POST', '/api/countdown/cancel', ['id' => $id])['cancelled']);
        self::assertTrue($this->call('GET', '/api/measuring')['countdown']['cancelling']);
        self::assertStringEqualsFile($state->cancelFile(), $id);

        // The measuring process sees it through its Interrupt and ends the run
        self::assertTrue($state->takeCancel());
        $countdown = $this->call('GET', '/api/measuring')['countdown'];
        self::assertSame(['done', true], [$countdown['phase'], $countdown['cancelled']]);
    }

    public function testTheTestShowsItsOverlayAndEndsIt(): void
    {
        $this->call('POST', '/api/countdown', ['gaps' => [1], 'via' => 'none']);

        self::assertSame('Test countdown of 1 s on the editor overlay only.', $this->call('POST', '/api/countdown/test')['log'][0] ?? null);

        $countdown = $this->call('GET', '/api/measuring')['countdown'];
        self::assertSame(['Countdown test', 'done', false], [$countdown['name'], $countdown['phase'], $countdown['cancelled']]);
    }

    /**
     * @param array<mixed> $body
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
