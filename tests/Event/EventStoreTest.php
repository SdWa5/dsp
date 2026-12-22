<?php

namespace App\Tests\Event;

use App\AppVersion;
use App\Event\EventStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class EventStoreTest extends TestCase
{
    private const EVENT = '2026-12-19-club';

    private string $directory;
    private EventStore $events;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/event-store-'.bin2hex(random_bytes(4));
        (new Filesystem())->dumpFile($this->directory.'/composer.json', '{"version": "9.8.7"}');
        $this->events = new EventStore($this->directory.'/events', $this->directory.'/event.json', new AppVersion($this->directory.'/composer.json'));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    private function file(string $name = 'context.md'): string
    {
        return $this->directory.'/events/'.self::EVENT.'/'.$name;
    }

    public function testNothingIsOpenAtFirst(): void
    {
        self::assertNull($this->events->current());
        self::assertSame([], $this->events->sessions());
        self::assertNull($this->events->note('18:05', 'DCX', 'written'));

        $this->expectExceptionObject(new \RuntimeException('Open an event first.', 409));
        $this->events->log('18:05', '1', 'note');
    }

    public function testANewEventGetsItsLog(): void
    {
        $this->events->open(self::EVENT);

        self::assertSame(self::EVENT, $this->events->current());
        $text = (string) file_get_contents($this->file());
        self::assertStringContainsString("## Host and versions\n\n- sdwa5-dsp 9.8.7\n\n## Rig\n", $text);
        self::assertStringEndsWith("## Log\n\n| Time | Step | Note |\n|---|---|---|\n", $text);
        self::assertSame([], $this->events->rows());
        self::assertSame(['temperature_c' => 20.0, 'inputs' => []], $this->events->spots());
    }

    public function testAnExistingLogIsOnlyAppendedTo(): void
    {
        $before = "# Club\n\n## Readings\n\n| Reading | Value |\n|---|---|\n| a | 1 |\n\n## Log\n\n| Time | Step | Note |\n|---|---|---|\n| 16:49 | 1 | created |";
        (new Filesystem())->dumpFile($this->file(), $before);

        $this->events->open(self::EVENT);
        self::assertStringEqualsFile($this->file(), $before);

        $this->events->log('18:05', '2', "two\nlines | and a pipe");
        self::assertStringEqualsFile($this->file(), $before."\n| 18:05 | 2 | two lines \\| and a pipe |\n");
        self::assertSame([
            ['time' => '16:49', 'step' => '1', 'note' => 'created'],
            ['time' => '18:05', 'step' => '2', 'note' => 'two lines | and a pipe'],
        ], $this->events->rows());
        self::assertSame(['18:05'], array_column($this->events->rows(1), 'time'));
    }

    public function testALogThatIsNotTheLastSectionGetsANewOne(): void
    {
        (new Filesystem())->dumpFile($this->file(), "# Club\n\n## Log\n\n| Time | Step | Note |\n|---|---|---|\n\n## Later\n\ntext\n");
        $this->events->open(self::EVENT);
        $this->events->log('18:05', '', 'note');

        self::assertStringEndsWith("## Later\n\ntext\n\n## Log\n\n| Time | Step | Note |\n|---|---|---|\n| 18:05 |  | note |\n", (string) file_get_contents($this->file()));
        self::assertSame([['time' => '18:05', 'step' => '', 'note' => 'note']], $this->events->rows());
    }

    #[DataProvider('wrongRows')]
    public function testAWrongRowIsRefused(string $time, string $note): void
    {
        $this->events->open(self::EVENT);
        $before = (string) file_get_contents($this->file());
        self::assertNotNull($this->events->note($time, '', $note));
        self::assertStringEqualsFile($this->file(), $before);
    }

    /** @return iterable<string, array{string, string}> */
    public static function wrongRows(): iterable
    {
        yield 'no such hour' => ['24:00', 'note'];
        yield 'one digit' => ['8:05', 'note'];
        yield 'a line break' => ["18:05\n", 'note'];
        yield 'nothing to note' => ['18:05', " \n"];
    }

    #[DataProvider('wrongNames')]
    public function testAWrongNameIsRefused(string $name): void
    {
        try {
            $this->events->open($name);
            self::fail('Opened '.$name);
        } catch (\InvalidArgumentException) {
            self::assertDirectoryDoesNotExist($this->directory.'/events');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function wrongNames(): iterable
    {
        yield 'a path' => ['../x'];
        yield 'a path behind a day' => ['2026-12-19-x/../../y'];
        yield 'no day' => ['club'];
        yield 'capitals' => ['2026-12-19-Club'];
        yield 'nothing' => [''];
    }

    public function testListsEventsNewestFirstAndOnlyThose(): void
    {
        foreach (['2026-12-12-a', '2026-12-19-b', 'notes'] as $name) {
            (new Filesystem())->mkdir($this->directory.'/events/'.$name);
        }

        self::assertSame(['2026-12-19-b', '2026-12-12-a'], $this->events->sessions());
        self::assertSame($this->directory.'/events/2026-12-12-a', $this->events->directory('2026-12-12-a'));
        $this->expectException(\InvalidArgumentException::class);
        $this->events->directory('../events/notes');
    }

    public function testTheFormerPlacesAreKept(): void
    {
        $this->events->open(self::EVENT);
        $spot = ['mic' => 'M1', 'spot' => 'P1', 'distance_cm' => 500, 'height_cm' => null];
        foreach ([18, 19, 21.5] as $temperature) {
            $this->events->saveSpots(['temperature_c' => $temperature, 'inputs' => ['1' => $spot]]);
        }

        self::assertSame(['temperature_c' => 21.5, 'inputs' => [1 => ['mic' => 'M1', 'spot' => 'P1', 'distance_cm' => 500.0, 'height_cm' => null]]], $this->events->spots());
        $kept = array_map(static fn (string $file): mixed => json_decode((string) file_get_contents($file), true)['temperature_c'], glob($this->file('spots-*.json')) ?: []);
        sort($kept);
        self::assertSame([18.0, 19.0], $kept);
    }

    /**
     * @param array<mixed> $spots
     */
    #[DataProvider('wrongSpots')]
    public function testWrongPlacesAreRefused(array $spots): void
    {
        $this->events->open(self::EVENT);
        try {
            $this->events->saveSpots($spots);
            self::fail('Saved wrong places');
        } catch (\InvalidArgumentException) {
            self::assertFileDoesNotExist($this->file('spots.json'));
        }
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function wrongSpots(): iterable
    {
        yield 'no temperature' => [['inputs' => []]];
        yield 'too hot' => [['temperature_c' => 51, 'inputs' => []]];
        yield 'no inputs' => [['temperature_c' => 20]];
        yield 'no such input' => [['temperature_c' => 20, 'inputs' => ['33' => []]]];
        yield 'too close' => [['temperature_c' => 20, 'inputs' => ['1' => ['distance_cm' => 9]]]];
        yield 'too high' => [['temperature_c' => 20, 'inputs' => ['1' => ['height_cm' => 1001]]]];
        yield 'a text as distance' => [['temperature_c' => 20, 'inputs' => ['1' => ['distance_cm' => '500']]]];
    }
}
