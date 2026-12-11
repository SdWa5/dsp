<?php

namespace App\Tests\Tuning;

use App\Tuning\ComparisonRun;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComparisonRunTest extends TestCase
{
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
}
