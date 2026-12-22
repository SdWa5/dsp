<?php

namespace App\Tests\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\HistoryPatch;
use App\Measurement\RecorderFactory;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeDuplex;
use App\Tests\Support\TuningBase;
use App\Tuning\DirectSet;
use App\Tuning\RigFactory;
use App\Tuning\Tuning;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DirectSetTest extends TestCase
{
    private BridgeProcess $bridge;
    private BridgeClient $client;
    private string $directory;
    private Tuning $tuning;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-direct-'.bin2hex(random_bytes(4));
        $this->bridge = new BridgeProcess();
        $this->client = new BridgeClient($this->bridge->socket);
        TuningBase::apply($this->client);
        $this->tuning = new Tuning($this->client, $this->directory, new RigFactory(new FakeDuplex(new RecorderFactory())));
    }

    protected function tearDown(): void
    {
        $this->bridge->stop();
        (new Filesystem())->remove($this->directory);
    }

    public function testWritesReadsBackAndCountsThePathsAsTouched(): void
    {
        $this->tuning->start(['rig' => 'laptop'], ['low' => [8], 'high' => [9]]);

        $result = DirectSet::run($this->client, $this->tuning, ['outputs.0.gain' => 270, 'outputs.1.gain' => 280]);

        self::assertSame(['changes' => [['path' => 'outputs.0.gain', 'before' => 280, 'after' => 270, 'now' => 270]], 'missing' => []], $result);
        self::assertSame(['outputs.0.gain'], $this->tuning->session()?->touched);
        $this->tuning->revert();
        self::assertSame(280, $this->gain());
    }

    public function testWorksWithoutASession(): void
    {
        self::assertCount(1, DirectSet::run($this->client, $this->tuning, ['outputs.0.gain' => 275])['changes']);
        self::assertSame(['changes' => [], 'missing' => []], DirectSet::run($this->client, $this->tuning, ['outputs.0.gain' => 275]));
        self::assertNull($this->tuning->session());
    }

    public function testAValueOutOfRangeWritesNothing(): void
    {
        $this->tuning->start(['rig' => 'laptop'], ['low' => [8]]);
        try {
            DirectSet::run($this->client, $this->tuning, ['outputs.0.gain' => 270, 'outputs.1.delay' => 40000]);
            self::fail('Expected a refusal.');
        } catch (\Exception $e) {
            self::assertStringContainsString('Delay must be 0..32640', $e->getMessage());
        }
        self::assertSame(280, $this->gain());
        self::assertSame([], $this->tuning->session()?->touched);
    }

    private function gain(): mixed
    {
        $state = $this->client->request('state');
        self::assertIsArray($state);

        return HistoryPatch::get($state, 'outputs.0.gain');
    }
}
