<?php

namespace App\Tests\Tuning;

use App\Measurement\CaptureSource;
use App\Tuning\ComparisonRun;
use App\Tuning\Runner;
use App\Tuning\TakeSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComparisonRunTest extends TestCase
{
    private const SOURCES = ['Internal Mic', 'Headset Mic', 'Front Mic'];
    private const DEVICE = 'plughw:CARD=PCH,DEV=0';

    private string $dir;
    /** @var list<string> */
    private array $events = [];
    private int $selected = 1;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/comparison-run-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->dir);
    }

    public function testParsesMicsAndSignals(): void
    {
        self::assertSame(['name' => 'headset', 'source' => null], ComparisonRun::mic('headset'));
        self::assertSame(['name' => 'notebook', 'source' => 'Internal Mic'], ComparisonRun::mic('notebook:Internal Mic'));
        self::assertSame(['name' => 'quiet', 'rig' => ['level' => -30.0, 'seed' => 7]], ComparisonRun::signal('quiet:level=-30,seed=7'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        yield 'mic with capitals' => ['mic', 'Headset'];
        yield 'mic with a dash' => ['mic', 'head-set'];
        yield 'empty source' => ['mic', 'headset:'];
        yield 'signal without values' => ['signal', 'quiet'];
        yield 'unknown key' => ['signal', 'x:foo=1'];
        yield 'fractional seed' => ['signal', 'x:seed=1.5'];
        yield 'text level' => ['signal', 'x:level=loud'];
    }

    #[DataProvider('refused')]
    public function testRefusesBadValues(string $kind, string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        'mic' === $kind ? ComparisonRun::mic($value) : ComparisonRun::signal($value);
    }

    public function testPlansMicThenSignalThenRepeat(): void
    {
        $plan = ComparisonRun::plan(
            [ComparisonRun::mic('headset:Headset Mic'), ComparisonRun::mic('notebook')],
            [ComparisonRun::signal('pink:level=-20'), ComparisonRun::signal('quiet:level=-30')],
            2,
            [],
        );

        self::assertSame([
            'cmp-headset-pink-1', 'cmp-headset-pink-2', 'cmp-headset-quiet-1', 'cmp-headset-quiet-2',
            'cmp-notebook-pink-1', 'cmp-notebook-pink-2', 'cmp-notebook-quiet-1', 'cmp-notebook-quiet-2',
        ], array_column($plan, 'name'));
        self::assertSame('Headset Mic', $plan[0]['source']);
        self::assertSame(['level' => -30.0], $plan[2]['rig']);
    }

    public function testNumbersContinueAfterExistingTakes(): void
    {
        $plan = ComparisonRun::plan([ComparisonRun::mic('headset')], [], 3, ['cmp-headset-2', 'cmp-headset-quiet-5', 'cmp-headset-1.context']);

        self::assertSame(['cmp-headset-3', 'cmp-headset-4', 'cmp-headset-5'], array_column($plan, 'name'));
        self::assertSame([], $plan[0]['rig']);
    }

    public function testRefusesDuplicatesNoMicsAndNoRepeats(): void
    {
        foreach ([
            static fn () => ComparisonRun::plan([ComparisonRun::mic('a'), ComparisonRun::mic('a:X')], [], 1, []),
            static fn () => ComparisonRun::plan([ComparisonRun::mic('a')], [ComparisonRun::signal('s:level=1'), ComparisonRun::signal('s:level=2')], 1, []),
            static fn () => ComparisonRun::plan([], [], 1, []),
            static fn () => ComparisonRun::plan([ComparisonRun::mic('a')], [], 0, []),
        ] as $k => $call) {
            try {
                $call();
                self::fail('Case '.$k.' was not refused.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testRunSelectsEachMicsSourceTakesThroughTheRunnerAndRestores(): void
    {
        $steps = ComparisonRun::plan([ComparisonRun::mic('headset:Front Mic'), ComparisonRun::mic('notebook:Internal Mic')], [ComparisonRun::signal('quiet:level=-30,seed=7')], 2, []);
        $capture = $this->capture();

        $rows = ComparisonRun::run($this->runner($steps, $capture), $steps, $capture, self::DEVICE, [], 0, 0, 0);

        self::assertSame(['cmp-headset-quiet-1', 'cmp-headset-quiet-2', 'cmp-notebook-quiet-1', 'cmp-notebook-quiet-2'], array_column($rows, 'take'));
        self::assertSame([
            'source Front Mic', 'take cmp-headset-quiet-1 seed 7',
            'source Front Mic', 'take cmp-headset-quiet-2 seed 7',
            'source Internal Mic', 'take cmp-notebook-quiet-1 seed 7',
            'source Internal Mic', 'take cmp-notebook-quiet-2 seed 7',
            'source Headset Mic',
        ], $this->events);
        self::assertSame('Headset Mic', $capture->get(self::DEVICE)['source']);
        self::assertFileExists($this->dir.'/cmp-notebook-quiet-2.json');
    }

    public function testRunRestoresTheSourceWhenATakeFails(): void
    {
        $steps = ComparisonRun::plan([ComparisonRun::mic('headset:Front Mic')], [], 1, []);
        $capture = $this->capture();

        try {
            ComparisonRun::run($this->runner($steps, $capture, fail: true), $steps, $capture, self::DEVICE, [], 0, 0, 0);
            self::fail('The failing take did not throw.');
        } catch (\RuntimeException $e) {
            self::assertSame('no sound card', $e->getMessage());
        }

        self::assertSame(['source Front Mic', 'source Headset Mic'], $this->events);
    }

    public function testRunRefusesAnUnknownSourceBeforeTheFirstTake(): void
    {
        $steps = ComparisonRun::plan([ComparisonRun::mic('headset'), ComparisonRun::mic('phone:Phone Mic')], [], 1, []);
        $capture = $this->capture();

        try {
            ComparisonRun::run($this->runner($steps, $capture), $steps, $capture, self::DEVICE, [], 0, 0, 0);
            self::fail('The unknown source was not refused.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('"Phone Mic"', $e->getMessage());
        }

        self::assertSame([], $this->events);
    }

    public function testRunWithoutSourcesLeavesTheCardAlone(): void
    {
        $steps = ComparisonRun::plan([ComparisonRun::mic('headset')], [], 1, []);
        $capture = $this->capture();

        ComparisonRun::run($this->runner($steps, $capture), $steps, $capture, self::DEVICE, [], 0, 0, 0);

        self::assertSame(['take cmp-headset-1 seed 0'], $this->events);
    }

    /**
     * A card with the three sources of the home notebook, Headset Mic selected; every cset is an event.
     */
    private function capture(): CaptureSource
    {
        return new CaptureSource(function (array $arguments): string {
            if ('cset' === $arguments[2]) {
                $this->events[] = 'source '.$arguments[4];
                $this->selected = (int) array_search($arguments[4], self::SOURCES, true);
            }
            $items = implode("\n", array_map(static fn (int $k, string $source): string => \sprintf("  ; Item #%d '%s'", $k, $source), array_keys(self::SOURCES), self::SOURCES));

            return "numid=6,iface=MIXER,name='Capture Source'\n  ; type=ENUMERATED,access=rw------,values=1,items=3\n".$items."\n  : values=".$this->selected."\n";
        });
    }

    /**
     * A Runner whose takes copy the fixture good.json and whose listens, fans and sleeps do nothing.
     *
     * @param list<array{name: string, mic: string, source: ?string, rig: array<string, int|float>}> $steps
     */
    private function runner(array $steps, CaptureSource $capture, bool $fail = false): Runner
    {
        return new Runner(
            $this->dir,
            function (string $name, int $seed) use ($fail): TakeSet {
                if ($fail) {
                    throw new \RuntimeException('no sound card');
                }
                $this->events[] = \sprintf('take %s seed %d', $name, $seed);
                $json = $this->dir.'/'.$name.'.json';
                copy(__DIR__.'/../fixtures/low-snr/good.json', $json);
                $set = TakeSet::fromArray(json_decode((string) file_get_contents($json), true));

                return new TakeSet($set->shots, $set->transfers, $set->levels, files: ['json' => $json], noise: $set->noise, snr: $set->snr);
            },
            static fn (string $path): ?array => null,
            ComparisonRun::mixer($steps, $capture, self::DEVICE),
            static function (int $pwm): void {
            },
            static function (int $seconds): void {
            },
            static function (string $line): void {
            },
        );
    }
}
