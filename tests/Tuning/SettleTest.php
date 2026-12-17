<?php

namespace App\Tests\Tuning;

use App\AutoEq\AutoEq;
use App\AutoEq\FittedBand;
use App\Bridge\BridgeException;
use App\Measurement\RecorderFactory;
use App\Model\Device;
use App\Tests\Support\ScriptedBridge;
use App\Tuning\DspSet;
use App\Tuning\Settle;
use PHPUnit\Framework\TestCase;

/**
 * A device that drops off has not taken its writes, although the bridge's queue is empty.
 */
final class SettleTest extends TestCase
{
    /** @var list<ScriptedBridge> */
    private array $bridges = [];

    protected function tearDown(): void
    {
        array_map(static fn (ScriptedBridge $bridge) => $bridge->stop(), $this->bridges);
    }

    /**
     * @param list<array<string, mixed>> $statuses
     */
    private function bridge(array $statuses): ScriptedBridge
    {
        return $this->bridges[] = new ScriptedBridge($statuses);
    }

    public function testALostDeviceIsNotSettled(): void
    {
        $bridge = $this->bridge([['queued' => 2], ['connected' => false]]);

        $this->expectException(BridgeException::class);
        $this->expectExceptionMessage('not connected');
        Settle::wait($bridge->client());
    }

    public function testALostSecondDspIsNotSettled(): void
    {
        $set = new DspSet([$this->bridge([[]])->client(), $this->bridge([['connected' => false]])->client()]);

        $this->expectException(BridgeException::class);
        $this->expectExceptionMessage('not connected');
        Settle::wait($set);
    }

    public function testAutoEqApplyFailsWhenTheDeviceDropsOff(): void
    {
        $bridge = $this->bridge([['queued' => 2], ['connected' => false]]);
        $autoEq = new AutoEq($bridge->client(), sys_get_temp_dir(), new RecorderFactory());
        $state = Device::parse((string) file_get_contents(__DIR__.'/../../resources/factory_config.bin'))->toArray();

        $this->expectException(BridgeException::class);
        $this->expectExceptionMessage('not connected');
        $autoEq->apply($state, [8], 2, [new FittedBand(100, 130, 25)]);
    }

    public function testAutoEqApplyFailsWhenABandIsMissing(): void
    {
        $state = Device::parse((string) file_get_contents(__DIR__.'/../../resources/factory_config.bin'))->toArray();
        $bridge = $this->bridges[] = new ScriptedBridge([[]], [], $state);
        $autoEq = new AutoEq($bridge->client(), sys_get_temp_dir(), new RecorderFactory());

        $this->expectException(BridgeException::class);
        $this->expectExceptionMessage('The device did not take Out1 band 1, Out1 band 2');
        $autoEq->apply($state, [8], 2, [new FittedBand(100, 130, 25)]);
    }
}
