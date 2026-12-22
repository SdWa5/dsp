<?php

namespace App\Tests\Controller;

use App\AutoEq\TargetCurve;
use App\Tests\Support\BandTake;
use App\Tests\Support\Crew;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class VenueControllerTest extends WebTestCase
{
    private const EVENT = '2026-12-19-club';
    private const HALL = '2026-12-16-test-hall';

    private KernelBrowser $browser;
    /** @var array<string, string> */
    private array $paths;

    protected function setUp(): void
    {
        $this->browser = Crew::login(self::createClient());
        $this->paths = [];
        foreach (['measurements_dir', 'event_file', 'calibration_dir'] as $name) {
            $path = self::getContainer()->getParameter('sdwa5_dsp.'.$name);
            self::assertIsString($path);
            self::assertStringContainsString('-test', $path);
            $this->paths[$name] = $path;
        }
        (new Filesystem())->remove($this->paths);
        $this->api('/open', ['slug' => self::EVENT]);
        $this->take(self::EVENT, 'stack-after', [1 => BandTake::flat(0, ['63.1' => 9]), 2 => BandTake::flat(0, ['63.1' => 5])], -8);
        $this->take(self::EVENT, 'top-l', [1 => BandTake::flat(-3), 2 => BandTake::flat(-3)], -20);
        $this->take(self::HALL, 'stack-final', [1 => BandTake::flat(0, ['63.1' => 3]), 3 => BandTake::flat(0, ['63.1' => 3])], -20);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->paths);
        parent::tearDown();
    }

    /**
     * @param array<int, array<array-key, float|int|null>> $channels
     */
    private function take(string $session, string $set, array $channels, float $gain): void
    {
        foreach ([1, 2, 3] as $n) {
            (new Filesystem())->dumpFile(\sprintf('%s/%s/%s-r%d.json', $this->paths['measurements_dir'], $session, $set, $n), (string) json_encode(BandTake::of($channels, null, ['Out5' => $gain])));
        }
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

    public function testListsTheSetsOfASessionWithoutTheBadOnes(): void
    {
        self::assertSame(['stack-after', 'top-l'], $this->api('/venue')['sets']);
        self::assertSame(['stack-final'], $this->api('/venue?session='.self::HALL)['sets']);
        $this->api('/venue?session=2026-01-01-nowhere', null, 400);

        $this->api('/takes/flag', ['set' => 'top-l', 'flag' => 'bad', 'note' => 'door']);
        self::assertSame(['stack-after'], $this->api('/venue')['sets']);
        self::assertStringContainsString('top-l', $this->api('/venue', ['set' => 'stack-after', 'ref_set' => 'top-l', 'compare' => 'stack-after'], 400)['error']);
    }

    public function testComparesWithTheHallSpotBySpot(): void
    {
        $body = ['set' => 'stack-after', 'session' => self::HALL, 'compare' => 'stack-final', 'pairs' => ['1' => 1, '2' => 3]];

        $answer = $this->api('/venue', $body);
        $band = array_column($answer['bands'], null, 'label')['63Hz'];
        self::assertEqualsWithDelta(6.0, $band['spots'][1]['difference'], 1e-6);
        self::assertEqualsWithDelta(4.0, $band['mean'], 1e-6);
        self::assertSame([], $answer['warnings']);

        $this->api('/venue', ['pairs' => ['1' => 1]] + $body, 400);
        $this->api('/venue', ['compare' => 'nothing'] + $body, 400);
        $this->api('/venue', ['cal' => ['2' => '../secret.txt']] + $body, 400);
    }

    public function testComparesWithinTheEventAndWarnsAboutAnotherDrive(): void
    {
        $answer = $this->api('/venue', ['set' => 'stack-after', 'ref_set' => 'top-l', 'compare' => 'stack-after']);

        self::assertEqualsWithDelta(3.0, $answer['bands'][0]['mean'], 1e-6);
        self::assertCount(1, $answer['warnings']);
        self::assertStringContainsString('Out5 at -8 dB and top-l at -20 dB', $answer['warnings'][0]);
    }

    public function testWritesTheReferenceAsATargetOnce(): void
    {
        $body = ['session' => self::HALL, 'compare' => 'stack-final', 'name' => 'hall', 'time' => '18:05'];

        self::assertSame(['target' => 'target-hall.txt'], $this->api('/venue/target', $body));
        TargetCurve::parse(\sprintf('file:%s/%s/target-hall.txt', $this->paths['measurements_dir'], self::EVENT));
        self::assertStringContainsString('target-hall.txt from stack-final', json_encode($this->api('')['rows'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        $this->api('/venue/target', $body, 400);
        $this->api('/venue/target', ['name' => '../hall'] + $body, 400);
    }
}
