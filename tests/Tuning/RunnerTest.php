<?php

namespace App\Tests\Tuning;

use App\Tuning\Runner;
use App\Tuning\TakeSet;
use PHPUnit\Framework\TestCase;

/**
 * The take series with fake closures: takes are the fixtures of tests/fixtures/low-snr, the listens return
 * scripted readings, and the room floor is the lead noise of the good take.
 */
final class RunnerTest extends TestCase
{
    private string $dir;
    /** @var list<string> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/runner-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->dir);
    }

    public function testCleanTakeLowersTheFloorAndRunsOnce(): void
    {
        $rows = $this->runner(['quiet', 'quiet'], 'good')->run(Runner::plan([['bose', 'headset']], [1], 't-{speakers}-{mic}-{seed}'), ['headset' => self::floor(2.0)], 60, 3, 120);
        self::assertSame('t-bose-headset-1', $rows[0]['take']);
        self::assertSame('ok', $rows[0]['state']);
        self::assertSame(1, $rows[0]['tries']);
        self::assertSame(-2.0, $rows[0]['excess']['db'] ?? null);
        self::assertSame(13.08, $rows[0]['snr']);
        self::assertSame(['fan 255', 'sleep 60', 'fan 102', 'sleep 2', 'mixer bose headset', 'listen t-bose-headset-1.room-before.wav', 'take t-bose-headset-1 seed 1', 'listen t-bose-headset-1.room-after.wav', 'fan 255'], \array_slice($this->events, 0, 9));
        $context = json_decode((string) file_get_contents($this->dir.'/t-bose-headset-1.context.json'), true);
        self::assertSame('ok', $context['room']['state']);
    }

    public function testDisturbedTakeIsFlaggedKeptAndRetaken(): void
    {
        $rows = $this->runner(['loud', 'quiet', 'quiet', 'quiet'], 'good')->run(Runner::plan([['bose', 'headset']], [1], 't-{seed}'), ['headset' => self::floor()], 0, 3, 120);
        self::assertSame('ok', $rows[0]['state']);
        self::assertSame(2, $rows[0]['tries']);
        self::assertContains('sleep 120', $this->events);
        self::assertFileExists($this->dir.'/t-1.DISTURBED-room-noise-1.json');
        self::assertFileExists($this->dir.'/t-1.DISTURBED-room-noise-1.context.json');
        self::assertFileExists($this->dir.'/t-1.json');
        $context = json_decode((string) file_get_contents($this->dir.'/t-1.DISTURBED-room-noise-1.context.json'), true);
        self::assertSame('disturbed', $context['room']['state']);
        self::assertEquals(10.0, $context['room']['excess']['db']);
    }

    public function testRetriesEndDisturbed(): void
    {
        $rows = $this->runner(array_fill(0, 8, 'loud'), 'good')->run(Runner::plan([['bose', 'headset']], [1], 't-{seed}'), ['headset' => self::floor()], 0, 2, 5);
        self::assertSame('disturbed', $rows[0]['state']);
        self::assertSame(3, $rows[0]['tries']);
        self::assertFileExists($this->dir.'/t-1.DISTURBED-room-noise-3.json');
        self::assertFileDoesNotExist($this->dir.'/t-1.json');
    }

    public function testUnseededFloorDeadTakeAndExistingTake(): void
    {
        touch($this->dir.'/t-2.json');
        $rows = $this->runner(array_fill(0, 4, 'loud'), 'muted-mic')->run(Runner::plan([['notebook', 'internal']], [1, 2], 't-{seed}'), [], 0, 3, 5);
        self::assertSame(['dead', 'exists'], array_column($rows, 'state'));
        self::assertSame(1, $rows[0]['tries']);
        self::assertNull($rows[0]['excess']);
    }

    /**
     * @param list<string> $listens loud or quiet per listen, in order
     */
    private function runner(array $listens, string $fixture): Runner
    {
        $floor = self::floor();

        return new Runner(
            $this->dir,
            function (string $name, int $seed) use ($fixture): TakeSet {
                $this->events[] = \sprintf('take %s seed %d', $name, $seed);
                $json = $this->dir.'/'.$name.'.json';
                copy(__DIR__.'/../fixtures/low-snr/'.$fixture.'.json', $json);
                $set = TakeSet::fromArray(json_decode((string) file_get_contents($json), true));

                return new TakeSet($set->shots, $set->transfers, $set->levels, files: ['json' => $json], noise: $set->noise, snr: $set->snr);
            },
            function (string $path) use (&$listens, $floor): array {
                $this->events[] = 'listen '.basename($path);
                touch($path);
                $loud = 'loud' === array_shift($listens);

                return array_map(static fn (array $o): array => ['hz' => $o['hz'], 'db' => $o['db'] + ($loud && 1000 === (int) $o['hz'] ? 10.0 : 0.0)], $floor);
            },
            function (string $speakers, string $mic): void {
                $this->events[] = "mixer $speakers $mic";
            },
            function (int $pwm): void {
                $this->events[] = "fan $pwm";
            },
            function (int $seconds): void {
                $this->events[] = "sleep $seconds";
            },
            static function (string $line): void {
            },
        );
    }

    /**
     * @return list<array{hz: float, db: float}>
     */
    private static function floor(float $offset = 0.0): array
    {
        $take = json_decode((string) file_get_contents(__DIR__.'/../fixtures/low-snr/good.json'), true);

        return array_values(array_map(static fn (array $o): array => ['hz' => (float) $o['hz'], 'db' => (float) $o['db'] + $offset], $take['noise']));
    }
}
