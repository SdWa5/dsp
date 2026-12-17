<?php

namespace App\Tests\Controller;

use App\Measurement\Analyzer;
use App\Measurement\WavWriter;
use App\Tests\Support\Crew;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The analyzer API without arecord: the tests write the capture's state and WAV file themselves.
 */
final class AnalyzerControllerTest extends WebTestCase
{
    private KernelBrowser $browser;
    private string $directory;

    protected function setUp(): void
    {
        $this->browser = Crew::login(self::createClient());
        $directory = self::getContainer()->getParameter('sdwa5_dsp.analyzer_dir');
        self::assertIsString($directory);
        $this->directory = $directory;
        (new Filesystem())->remove($directory);
    }

    public function testStatusWithoutACapture(): void
    {
        $status = $this->call('GET', '/api/analyzer');
        self::assertFalse($status['running']);
        self::assertSame('default', $status['devices'][0]['id']);
    }

    public function testMeasuringStateHasTheLightShape(): void
    {
        $state = $this->call('GET', '/api/measuring');
        self::assertIsBool($state['measuring']);
        self::assertIsBool($state['listening']);
        self::assertIsList($state['captures']);
        // No analyzer runs in the tests, so every capture counts as a take
        self::assertFalse($state['listening']);
        self::assertSame([], array_filter(array_column($state['captures'], 'analyzer')));
        if ([] !== $state['captures']) {
            self::assertTrue($state['measuring']);
        }
    }

    public function testTheDefaultDeviceHasNoCaptureSource(): void
    {
        self::assertSame(['sources' => [], 'source' => null], $this->call('GET', '/api/analyzer/source?device=default'));
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/source', ['device' => 'default', 'source' => 'Headset Mic'], expect: 400));
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/source', ['device' => 'default'], expect: 400));
    }

    public function testAFrameNeedsARunningCapture(): void
    {
        self::assertArrayHasKey('error', $this->call('GET', '/api/analyzer/frame', expect: 409));
    }

    public function testFollowToggleAndTakeChoice(): void
    {
        self::assertTrue($this->call('POST', '/api/analyzer/follow', ['on' => true])['follow']);
        self::assertTrue($this->call('GET', '/api/analyzer')['follow']);
        self::assertFalse($this->call('POST', '/api/analyzer/follow', ['on' => false])['follow']);
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/follow', ['on' => 'yes'], 400));
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/select', ['source' => '/x.wav', 'mic' => 1], 400));
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/select', ['source' => '/x.wav'], 400));
    }

    public function testStartRefusesTheSameInputTwice(): void
    {
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/start', ['mic' => 2, 'reference' => 2], 400));
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/start', ['mic' => 'x'], 400));
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/start', ['mics' => [1, 2, 3], 'reference' => 3], 400));
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/start', ['mics' => [1, 1]], 400));
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/start', ['mics' => []], 400));
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/start', ['mics' => [1, '2']], 400));
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/start', ['mics' => range(1, Analyzer::MICS + 1)], 400));
        self::assertArrayHasKey('error', $this->call('POST', '/api/analyzer/start', ['mics' => [0, 2]], 400));
    }

    public function testAFrameOfTheCapturedFile(): void
    {
        mkdir($this->directory, 0o775, true);
        $reference = array_map(static fn (int $i): float => 0.5 * sin(2 * M_PI * 1000 * $i / 48000), range(0, 9999));
        $mic = array_map(static fn (float $v): float => 0.25 * $v, $reference);
        WavWriter::write($this->directory.'/live.wav', [$mic, $reference], 24, 48000);
        file_put_contents($this->directory.'/state.json', json_encode([
            'pid' => 999999999, 'device' => 'default', 'channels' => 2, 'mic' => 1, 'reference' => 2, 'started' => time(), 'seconds' => 60,
        ]));

        self::assertNull($this->call('GET', '/api/analyzer/frame?size=8192&window=hann&per_octave=6')['frame'], 'No frame before the worker ran');
        $analyzer = self::getContainer()->get(Analyzer::class);
        self::assertInstanceOf(Analyzer::class, $analyzer);
        self::assertIsArray($analyzer->step(3));
        $frame = $this->call('GET', '/api/analyzer/frame?size=8192&window=hann&per_octave=6')['frame'];
        self::assertSame(3, $frame['seq']);
        self::assertSame(6, $frame['settings']['per_octave']);
        // The frame a crew wifi client gets per poll
        self::assertLessThan(8000, \strlen((string) $this->browser->getResponse()->getContent()));
        self::assertFalse($frame['running']);
        self::assertFalse($frame['following']);
        self::assertFalse($frame['ended']);
        self::assertSame(\count($frame['freqs']), \count($frame['mics'][0]['re']));
        self::assertNull($frame['mics'][0]['delay'], 'The delay search needs 32768 frames');
        self::assertArrayHasKey('error', $this->call('GET', '/api/analyzer/frame?size=1000', expect: 400));
        self::assertArrayHasKey('error', $this->call('GET', '/api/analyzer/frame?delays=1-5', expect: 400));
        self::assertArrayHasKey('error', $this->call('GET', '/api/analyzer/frame?delays=1:99999', expect: 400));
        self::assertNotNull($this->call('GET', '/api/analyzer/frame?size=8192&window=hann&per_octave=6&delays=1:48')['frame']);
        self::assertSame([1 => 48], json_decode((string) file_get_contents($this->directory.'/settings.json'), true)['delays']);

        self::assertNotNull($analyzer->step(4), 'A step still computes while the state exists');
        self::assertFalse($this->call('POST', '/api/analyzer/stop')['running']);
        self::assertFalse($analyzer->step(5), 'The worker ends once the capture is stopped');
        self::assertFileDoesNotExist($this->directory.'/state.json');
    }

    public function testAFrameOfThreeMicsAndAReference(): void
    {
        mkdir($this->directory, 0o775, true);
        $reference = array_map(static fn (int $i): float => 0.5 * sin(2 * M_PI * 1000 * $i / 48000), range(0, 9999));
        $mic = array_map(static fn (float $v): float => 0.25 * $v, $reference);
        WavWriter::write($this->directory.'/live.wav', [$mic, $mic, $mic, $reference], 24, 48000);
        file_put_contents($this->directory.'/state.json', json_encode([
            'pid' => 999999999, 'device' => 'default', 'channels' => 4, 'mics' => [1, 2, 3], 'reference' => 4, 'started' => time(), 'seconds' => 60,
        ]));
        $analyzer = self::getContainer()->get(Analyzer::class);
        self::assertInstanceOf(Analyzer::class, $analyzer);

        $this->call('GET', '/api/analyzer/frame?size=8192&window=hann&per_octave=12');
        self::assertIsArray($analyzer->step(1));
        $answer = $this->call('GET', '/api/analyzer/frame?size=8192&window=hann&per_octave=12');

        self::assertSame([1, 2, 3], array_column($answer['frame']['mics'], 'input'));
        self::assertSame([1, 2, 3], $answer['status']['mics']);
        // Per mic about 5.5 kB of JSON at 1/12 octave, so three mics stay under 20 kB a poll
        self::assertLessThan(20000, \strlen((string) $this->browser->getResponse()->getContent()));
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $uri, ?array $body = null, int $expect = 200): array
    {
        $this->browser->request($method, $uri, server: ['HTTP_X_SDWA5_DSP' => '1'], content: null === $body ? '' : (string) json_encode($body));
        self::assertResponseStatusCodeSame($expect);
        $data = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($data);

        return $data;
    }
}
