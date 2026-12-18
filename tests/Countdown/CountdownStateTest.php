<?php

namespace App\Tests\Countdown;

use App\Bridge\BridgeClient;
use App\Countdown\CountdownFactory;
use App\Countdown\CountdownSettings;
use App\Countdown\CountdownState;
use App\Measurement\Interrupt;
use App\Measurement\Interrupted;
use App\Measurement\MeasurementState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * The shared state of the countdown overlay: phases, stale states of gone processes, and the Cancel button reaching
 * the measuring process through its Interrupt.
 */
final class CountdownStateTest extends TestCase
{
    private const OVERLAY = ['visual' => true, 'size' => 'normal', 'vibrate' => true];

    private string $directory;
    private string $proc;
    private float $now = 5000.0;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-countdown-state-'.bin2hex(random_bytes(4));
        $this->proc = $this->directory.'/proc';
        mkdir($this->proc.'/'.getmypid(), 0o777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    private function state(): CountdownState
    {
        return new CountdownState($this->directory.'/countdown', fn (): float => $this->now, $this->proc);
    }

    public function testNoStateBeforeTheFirstRun(): void
    {
        self::assertNull($this->state()->current());
        self::assertFalse($this->state()->takeCancel());
        self::assertFalse($this->state()->cancel('abc'));
    }

    public function testARunWhoseProcessIsGoneCountsAsNone(): void
    {
        $state = $this->state();
        $state->begin('take-1', 30, self::OVERLAY);
        self::assertSame(['countdown', 30.0], [$state->current()['phase'] ?? null, $state->current()['remaining'] ?? null]);

        rmdir($this->proc.'/'.getmypid());

        self::assertNull($state->current());
    }

    public function testARunPastItsExpectedEndCountsAsNone(): void
    {
        $state = $this->state();
        $id = $state->begin('take-1', 10, self::OVERLAY);
        $this->now += 10 + CountdownState::GRACE - 1;
        self::assertSame(0.0, $state->current()['remaining'] ?? null);
        $this->now += 2;
        self::assertNull($state->current(), 'a countdown whose request died');

        $id = $state->begin('take-2', 1, self::OVERLAY);
        $state->measuring($id, 20.0);
        $this->now += 20 + CountdownState::GRACE + 1;
        self::assertNull($state->current(), 'a take whose request died');
    }

    public function testTheCancelOfAnOldRunNeverReachesTheNextOne(): void
    {
        $state = $this->state();
        $old = $state->begin('take-1', 10, self::OVERLAY);
        $state->finish($old);
        self::assertFalse($state->cancel($old), 'that run is over');

        $new = $state->begin('take-2', 10, self::OVERLAY);
        self::assertFalse($state->cancel($old));
        file_put_contents($state->cancelFile(), $old);
        self::assertFalse($state->takeCancel(), 'a stale cancel file');

        self::assertTrue($state->cancel($new));
        $state->begin('take-3', 10, self::OVERLAY);
        self::assertFalse($state->takeCancel(), 'a new run drops the cancel of the one before');
    }

    public function testTheFirstProcessThatSeesTheCancelEndsTheRun(): void
    {
        $state = $this->state();
        $id = $state->begin('take-1', 10, self::OVERLAY);
        $state->measuring($id, 8.0);

        self::assertTrue($state->cancel($id));
        self::assertTrue($state->takeCancel());
        self::assertFalse($state->takeCancel());
        self::assertSame(['done', true, false], [$state->current()['phase'] ?? null, $state->current()['cancelled'] ?? null, $state->cancel($id)]);
    }

    public function testDropForgetsOnlyItsOwnRun(): void
    {
        $state = $this->state();
        $old = $state->begin('take-1', 10, self::OVERLAY);
        $state->begin('take-2', 10, self::OVERLAY);

        $state->drop($old);
        self::assertSame('take-2', $state->current()['name'] ?? null);
    }

    public function testAnInterruptWatchingTheStateStaysTriggered(): void
    {
        $state = $this->state();
        $interrupt = new Interrupt();
        $interrupt->watch($state->takeCancel(...));
        $id = $state->begin('take-1', 10, self::OVERLAY);
        self::assertFalse($interrupt->triggered());

        $state->cancel($id);

        self::assertTrue($interrupt->triggered());
        self::assertTrue($interrupt->triggered(), 'the cancel file is gone, the flag stays');
    }

    /**
     * The factory's player with its default wait, as a request runs it: another process presses Cancel during the
     * countdown, which stops within a slice of the wait and starts no take.
     */
    public function testTheCancelOfAnotherProcessStopsTheFactorysCountdown(): void
    {
        $directory = $this->directory.'/countdown';
        $factory = new CountdownFactory($directory, new MeasurementState($this->proc), __FILE__);
        $player = $factory->create(new BridgeClient($this->directory.'/bridge.sock'), new CountdownSettings(lead: 5, gaps: [5], via: 'none'));
        // The editor's Cancel half a second in: the id of state.json into the cancel file
        $editor = new Process(['sh', '-c', 'sleep 0.5; sed -n \'s/.*"id":"\([0-9a-f]*\)".*/\1/p\' "$0/state.json" > "$0/cancel"', $directory]);
        $editor->start();
        $started = microtime(true);

        try {
            $player->start('take-1', 10.0);
            self::fail('The take would have started.');
        } catch (Interrupted $e) {
            self::assertSame('Interrupted during the countdown.', $e->getMessage());
        } finally {
            $editor->wait();
        }

        self::assertLessThan(2.0, microtime(true) - $started);
        $current = $factory->state()->current();
        self::assertSame(['take-1', 'done', true], [$current['name'] ?? null, $current['phase'] ?? null, $current['cancelled'] ?? null]);
    }
}
