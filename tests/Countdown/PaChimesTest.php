<?php

namespace App\Tests\Countdown;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Countdown\CountdownPlayer;
use App\Countdown\CountdownSettings;
use App\Countdown\PaChimes;
use App\Measurement\Fade;
use App\Measurement\FileLock;
use App\Measurement\Interrupted;
use App\Measurement\Playback;
use App\Measurement\TestTone;
use App\Protocol\Channel;
use App\Protocol\Commands;
use App\Protocol\Scale;
use App\Tests\Support\BridgeProcess;
use PHPUnit\Framework\TestCase;

/**
 * The PA countdown against the bridge on the simulated device: the 8x8 is the same afterwards, also after an
 * interrupt, and nothing plays while a recording or another measurement runs.
 */
final class PaChimesTest extends TestCase
{
    private BridgeProcess $bridge;
    private BridgeClient $client;

    protected function setUp(): void
    {
        $this->bridge = new BridgeProcess();
        $this->client = new BridgeClient($this->bridge->socket);
    }

    protected function tearDown(): void
    {
        $this->bridge->stop();
    }

    /**
     * A player on Out3 at -20 dB whose waits call $wait instead of sleeping, so the test runs at the bridge's pace.
     *
     * @param \Closure(float): void   $wait
     * @param (\Closure(): bool)|null $busy
     */
    private function player(\Closure $wait, CountdownSettings $settings = new CountdownSettings(lead: 3, gaps: [2, 1], end: true), ?\Closure $busy = null): CountdownPlayer
    {
        $playback = new Playback($this->client, quiet: Playback::QUIET);
        $chimes = new PaChimes($this->client, $playback, [Channel::output(3)], -20.0, TestTone::parse('sine:1000'), 0.0, -6.0);

        return new CountdownPlayer($settings, $chimes, $playback, busy: $busy, wait: $wait, clock: static fn (): float => 0.0);
    }

    /**
     * @return array<mixed>
     */
    private function state(): array
    {
        $state = $this->client->request('state');
        self::assertIsArray($state);

        return $state;
    }

    /**
     * @return array<mixed>
     */
    private function bridgeStatus(): array
    {
        $status = $this->client->request('status');
        self::assertIsArray($status);

        return $status;
    }

    public function testTheCountdownPlaysASineOnTheOutputAndLeavesThe8x8AsItFoundIt(): void
    {
        $this->client->request('ride', ['channel' => 1, 'settings' => ['target' => -24]]);
        $before = $this->state();
        $riders = $this->bridgeStatus()['riders'];
        $between = [];
        $player = $this->player(function () use (&$between): void {
            $between[] = $this->state() + ['riders' => $this->bridgeStatus()['riders']];
        });

        $player->start();
        $player->end();

        // Gaps 2 and 1 chime at 3, 1 and 0 s left: it waits before the last two and between the end chimes
        self::assertCount(3, $between);
        foreach ($between as $during) {
            self::assertSame(TestTone::SINE, $during['tone_mode']);
            self::assertSame(17, $during['tone_freq'], '1 kHz');
            // Out3 holds at the floor between the chimes, every other output is muted, no rider rides
            self::assertSame(Scale::dbToGain(Fade::FLOOR_DB), $during['outputs'][2]['gain']);
            self::assertFalse($during['outputs'][2]['mute']);
            foreach ([0, 1, 3, 4, 5, 6, 7] as $index) {
                self::assertTrue($during['outputs'][$index]['mute'], 'Out'.($index + 1));
            }
            self::assertSame([], $during['riders']);
        }
        self::assertSame($before, $this->state());
        self::assertEquals($riders, $this->bridgeStatus()['riders']);
        self::assertFileDoesNotExist(Playback::restoreFile($this->bridge->socket));
    }

    public function testAnInterruptedCountdownStillPutsThe8x8Back(): void
    {
        $before = $this->state();
        $player = $this->player(static function (): void {
            throw new Interrupted('Interrupted during the countdown.');
        });

        try {
            $player->start();
            self::fail('The countdown went on.');
        } catch (Interrupted $e) {
            self::assertSame('Interrupted during the countdown.', $e->getMessage());
        }

        self::assertSame($before, $this->state());
        self::assertFileDoesNotExist(Playback::restoreFile($this->bridge->socket));
        // A countdown that did not finish starts no take, so there are no end chimes
        $player->end();
        self::assertSame($before, $this->state());
    }

    public function testNothingPlaysWhileARecordingRuns(): void
    {
        $before = $this->state();
        $player = $this->player(static fn () => self::fail('A chime played.'), busy: static fn (): bool => true);

        $this->expectException(BridgeException::class);
        $this->expectExceptionCode(409);
        $this->expectExceptionMessage('A recording runs, so the countdown does not play.');
        try {
            $player->start();
        } finally {
            self::assertSame($before, $this->state());
        }
    }

    public function testNothingPlaysWhileAnotherMeasurementHoldsTheLock(): void
    {
        $lock = FileLock::acquire(Playback::lockPath($this->bridge->socket), 'held by the test');
        $player = $this->player(static fn () => self::fail('A chime played.'));

        $this->expectException(BridgeException::class);
        $this->expectExceptionCode(409);
        $this->expectExceptionMessage('Another measurement is running on this bridge.');
        try {
            $player->start();
        } finally {
            fclose($lock);
        }
    }

    public function testNothingPlaysWhileAnEarlierMeasurementWaitsForItsRestore(): void
    {
        $file = Playback::restoreFile($this->bridge->socket);
        file_put_contents($file, json_encode(['time' => '2026-12-18T01:00:00+01:00', 'frames' => [], 'riders' => []], \JSON_THROW_ON_ERROR));
        $before = $this->state();

        try {
            $this->player(static fn () => self::fail('A chime played.'))->start();
            self::fail('The countdown played.');
        } catch (BridgeException $e) {
            self::assertStringContainsString('did not put the device back', $e->getMessage());
        }

        self::assertSame($before, $this->state());
        self::assertFileExists($file);
    }

    public function testAChimeRisesFromTheFloorToItsLevelAndDecaysToTheFloorExactly(): void
    {
        $gain = static fn (float $db): string => Playback::hex(Commands::gain(10, Scale::dbToGain($db)));
        $levels = [10 => ['raw' => Scale::dbToGain(0.0), 'during' => Scale::dbToGain(-20.0)]];

        $steps = PaChimes::ramp($levels, -6.0);

        self::assertCount(\count(PaChimes::UP) + \count(PaChimes::DOWN), $steps);
        self::assertSame([$gain(-43.0)], array_map(Playback::hex(...), $steps[0][0]), 'half way up in dB');
        self::assertSame([$gain(-26.0)], array_map(Playback::hex(...), $steps[1][0]), 'the trimmed gain 6 dB down');
        self::assertEqualsWithDelta(PaChimes::STEP + PaChimes::HOLD, $steps[1][1], 1e-9);
        self::assertSame([$gain(Fade::FLOOR_DB)], array_map(Playback::hex(...), $steps[\count($steps) - 1][0]));
        // A level below the floor stays at the floor
        self::assertSame([$gain(Fade::FLOOR_DB)], array_map(Playback::hex(...), PaChimes::ramp([10 => ['raw' => 0, 'during' => Scale::dbToGain(-55.0)]], -10.0)[1][0]));
    }
}
