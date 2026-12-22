<?php

namespace App\Tests\Measurement;

use App\Bridge\BridgeClient;
use App\Measurement\Interrupt;
use App\Measurement\MeasurePlan;
use App\Measurement\Measurer;
use App\Measurement\MeasureSet;
use App\Measurement\Playback;
use App\Preset\MatrixPreset;
use App\Protocol\Channel;
use App\Protocol\Commands;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeRecorderFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MeasureSetTest extends TestCase
{
    private static ?BridgeProcess $process = null;
    private string $directory;

    public static function setUpBeforeClass(): void
    {
        self::$process = new BridgeProcess();
    }

    public static function tearDownAfterClass(): void
    {
        self::$process?->stop();
        self::$process = null;
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/measure-set-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        FakeRecorderFactory::$probe = null;
        FakeRecorderFactory::$shape = null;
        (new Filesystem())->remove($this->directory);
    }

    private static function bridge(): BridgeClient
    {
        self::assertNotNull(self::$process);

        return new BridgeClient(self::$process->socket);
    }

    private static function plan(string $device = 'default'): MeasurePlan
    {
        return new MeasurePlan([Channel::output(7)], -10.0, Channel::output(8), 'pink', 2, 0.0, 0.0, $device, [1], 2);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function set(string $name = 'stack-before', int $repeats = 3, ?string $reason = null, array $context = [], ?Interrupt $interrupt = null, ?MeasurePlan $plan = null): array
    {
        return (new MeasureSet(new Measurer(new FakeRecorderFactory()), new MatrixPreset($this->directory.'/backups')))
            ->run(self::bridge(), $plan ?? self::plan(), $this->directory, $name, $repeats, $reason, [], $context, null, $interrupt);
    }

    /**
     * @return array<mixed>
     */
    private function json(string $file): array
    {
        return (array) json_decode((string) file_get_contents($this->directory.'/'.$file), true);
    }

    public function testThreeTakesThatAgree(): void
    {
        $before = self::bridge()->request('state');

        $set = $this->set(context: ['note' => 'doors closed', 'amp' => 'open']);

        self::assertSame(['stack-before-r1', 'stack-before-r2', 'stack-before-r3'], $set['takes']);
        self::assertSame('accepted', MeasureSet::verdict($set));
        self::assertSame('doors closed', $set['note']);
        self::assertArrayNotHasKey('error', $set);
        self::assertSame($before, self::bridge()->request('state'));
        self::assertEquals($set, $this->json('stack-before.set.json'));
        self::assertFileExists($this->directory.'/stack-before-8x8.bin');
        foreach ($set['takes'] as $take) {
            self::assertFileExists($this->directory.'/'.$take.'.wav');
            self::assertSame(2, $this->json($take.'.json')['reference_input']);
            $context = $this->json($take.'.context.json');
            self::assertSame('open', $context['amp']);
            self::assertArrayHasKey('load1', (array) $context['before']);
            self::assertArrayHasKey('load1', (array) $context['after']);
        }
        self::assertEquals([$set], MeasureSet::all($this->directory));
    }

    public function testWhatIsWrongIsRefusedBeforeAnyWrite(): void
    {
        FakeRecorderFactory::$probe = static function (): void { self::fail('Recorded.'); };
        (new Filesystem())->dumpFile($this->directory.'/stack-before-r2.wav', 'kept');
        $boost = new MeasurePlan(null, 3.0, null, 'pink', 2, 0.0, 0.0, 'default', [1], 2, true);
        foreach ([
            'stack-before-r2.wav exists already' => fn (): array => $this->set(),
            'A set is named' => fn (): array => $this->set('../stack'),
            'need a reason' => fn (): array => $this->set('new', 2),
            '1 to 10 takes' => fn (): array => $this->set('new', 11),
            'no positive trim' => fn (): array => $this->set('new', plan: $boost),
        ] as $message => $call) {
            try {
                $call();
                self::fail($message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        self::assertSame(['stack-before-r2.wav'], array_values(array_diff(scandir($this->directory) ?: [], ['.', '..'])));
        self::assertSame('kept', file_get_contents($this->directory.'/stack-before-r2.wav'));
    }

    public function testAnotherSetWithALongerNameIsNoConflict(): void
    {
        (new Filesystem())->dumpFile($this->directory.'/stack-room-r1.wav', '');

        self::assertCount(1, $this->set('stack', 1, 'quick look')['takes']);
    }

    public function testAChangeOfThe8x8EndsTheSet(): void
    {
        $bridge = self::bridge();
        $n = 0;
        FakeRecorderFactory::$probe = static function () use ($bridge, &$n): void {
            if (2 === ++$n) {
                $bridge->request('write', ['frames' => [Playback::hex(Commands::gain(Channel::input(1), 250))]]);
            }
        };

        $set = $this->set();

        self::assertSame(['stack-before-r1', 'stack-before-r2'], $set['takes']);
        self::assertStringContainsString('The 8x8 changed during take 2: inputs.0.gain', (string) $set['error']);
        self::assertNull($set['agreement']);
        self::assertStringStartsWith('ended after 2 of 3 takes: The 8x8 changed', MeasureSet::verdict($set));
        self::assertEquals($set, $this->json('stack-before.set.json'));
    }

    public function testACancelKeepsTheTakes(): void
    {
        $interrupt = new Interrupt();
        $n = 0;
        FakeRecorderFactory::$probe = static function () use ($interrupt, &$n): void {
            if (2 === ++$n) {
                $interrupt->trigger();
            }
        };

        $set = $this->set(interrupt: $interrupt);

        self::assertSame(['stack-before-r1'], $set['takes']);
        self::assertSame('Interrupted during the recording.', $set['error']);
        self::assertFileExists($this->directory.'/stack-before-r1.json');
        self::assertFileExists($this->directory.'/stack-before-r2.wav');
    }

    public function testAFlagIsKeptAndSingleTakesFormASet(): void
    {
        $this->set();
        (new Filesystem())->remove($this->directory.'/stack-before.set.json');

        $built = MeasureSet::all($this->directory);
        self::assertCount(1, $built);
        self::assertSame(['stack-before', 3, 2, null], [$built[0]['set'], \count($built[0]['takes']), $built[0]['seconds'], $built[0]['flag']]);
        self::assertSame('accepted', MeasureSet::verdict($built[0]));

        MeasureSet::flag($this->directory, 'stack-before', 'bad', 'truck');
        $set = MeasureSet::flag($this->directory, 'stack-before', null, 'was another take');
        self::assertNull($set['flag']);
        self::assertSame('truck; was another take', $set['note']);
        self::assertEquals([$set], MeasureSet::all($this->directory));

        $this->expectExceptionMessage('There is no set "other".');
        MeasureSet::flag($this->directory, 'other', 'bad', '');
    }
}
