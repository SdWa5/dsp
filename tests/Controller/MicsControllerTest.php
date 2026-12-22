<?php

namespace App\Tests\Controller;

use App\Protocol\Scale;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\Crew;
use App\Tests\Support\FakeRecorderFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MicsControllerTest extends WebTestCase
{
    private const EVENT = '2026-12-19-club';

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
        $files->dumpFile($this->paths['countdown_dir'].'/settings.json', '{"lead": 0, "end": false}');
        $this->api('/open', ['slug' => self::EVENT]);
    }

    protected function tearDown(): void
    {
        FakeRecorderFactory::$shape = null;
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

    /**
     * Mic n is tapped after n * 0.5 s, or in reverse, and input 3 is a quiet loopback.
     */
    private static function taps(bool $reverse = false): void
    {
        FakeRecorderFactory::$shape = static function (int $channel, array $samples) use ($reverse): array {
            $samples = array_fill(0, \count($samples), 0.0001);
            if ($channel < 3) {
                $samples[(int) (($reverse ? 3 - $channel : $channel) * 0.5 * Scale::SAMPLE_RATE)] = 0.1;
            }

            return array_values($samples);
        };
    }

    public function testTheMicCheckNumbersItsRecordings(): void
    {
        $body = ['mics' => [1, 2], 'reference_input' => 3, 'device' => 'default', 'seconds' => 2, 'time' => '18:05'];
        self::taps();
        $first = $this->api('/mics/check', $body);
        self::assertSame(['mic-check-1', true], [$first['take'], $first['ok']]);

        self::taps(true);
        $second = $this->api('/mics/check', $body);
        self::assertSame(['mic-check-2', false], [$second['take'], $second['ok']]);

        $directory = $this->paths['measurements_dir'].'/'.self::EVENT;
        foreach (['mic-check-1.wav', 'mic-check-1.check.json', 'mic-check-1.context.json', 'mic-check-2.wav'] as $file) {
            self::assertFileExists($directory.'/'.$file);
        }
        self::assertSame('mic-check-1: passed', $this->api('')['rows'][0]['note']);
        self::assertSame([], $this->api('/takes')['sets']);
        $this->api('/mics/check', ['seconds' => 61] + $body, 400);
    }

    public function testAMatchingSetGivesReadOnlyFiles(): void
    {
        $take = ['outputs' => '', 'mics' => [1, 2], 'reference_input' => 3, 'device' => 'default', 'seconds' => 2];
        $this->api('/takes', ['set' => 'match'] + $take);

        $answer = $this->api('/mics/match', ['set' => 'match', 'relative' => 1, 'time' => '18:20']);

        self::assertTrue($answer['accepted']);
        $file = self::EVENT.'-match-r1-in2.txt';
        self::assertSame(['2' => $file], $answer['files']);
        self::assertSame(['files' => [$file]], $this->api('/mics'));
        self::assertSame(0o444, fileperms($this->paths['calibration_dir'].'/'.self::EVENT.'-match-r3-in2.txt') & 0o777);
        self::assertStringStartsWith('match onto IN1 accepted: IN2 0.00 dB at', $this->api('')['rows'][0]['note']);
        self::assertStringContainsString('exists already', $this->api('/mics/match', ['set' => 'match'], 400)['error']);

        // A set taken with the new file cannot be matched again
        $this->api('/takes', ['set' => 'corrected', 'cal' => ['2' => $file]] + $take);
        self::assertStringContainsString('calibration file', $this->api('/mics/match', ['set' => 'corrected'], 400)['error']);
        $this->api('/mics/match', ['set' => 'none'], 400);
    }

    public function testMicsThatMovedWriteNothing(): void
    {
        $n = 0;
        FakeRecorderFactory::$shape = static function (int $channel, array $samples) use (&$n): array {
            $n += 1 === $channel ? 1 : 0;
            $gain = 2 === $channel ? 1 / $n : 1.0;

            return array_values(array_map(static fn (float $x): float => $x * $gain, $samples));
        };
        $this->api('/takes', ['set' => 'match', 'mics' => [1, 2], 'reference_input' => 3, 'device' => 'default', 'seconds' => 2]);

        $answer = $this->api('/mics/match', ['set' => 'match']);

        self::assertSame([false, []], [$answer['accepted'], $answer['files']]);
        self::assertFalse($answer['mics']['2']['accepted']);
        self::assertGreaterThan(9.0, $answer['mics']['2']['spread']);
        self::assertSame([], glob($this->paths['calibration_dir'].'/*') ?: []);
    }
}
