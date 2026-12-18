<?php

namespace App\Tests\Countdown;

use App\Bridge\BridgeClient;
use App\Countdown\BoardChimes;
use App\Countdown\Chimes;
use App\Countdown\CountdownPlayer;
use App\Countdown\CountdownSettings;
use App\Countdown\CountdownState;
use App\Countdown\Speech;
use App\Measurement\Interrupt;
use App\Measurement\Interrupted;
use App\Measurement\Playback;
use App\Measurement\WavReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * The player with chimes that only log, the overlay state it writes, the board chimes with a logging aplay, and the
 * speech.
 */
final class CountdownPlayerTest extends TestCase
{
    private string $directory;
    /** @var \ArrayObject<int, string> */
    private \ArrayObject $log;
    private float $now = 1000.0;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-countdown-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->log = new \ArrayObject();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /**
     * @param (\Closure(float): void)|null $wait runs after the logged wait
     */
    private function player(CountdownSettings $settings, ?Speech $speech = null, ?CountdownState $state = null, ?Interrupt $interrupt = null, ?\Closure $wait = null): CountdownPlayer
    {
        $log = $this->log;
        $chimes = new class($log) implements Chimes {
            /** @param \ArrayObject<int, string> $log */
            public function __construct(private readonly \ArrayObject $log)
            {
            }

            public function session(\Closure $body): void
            {
                $this->log[] = 'setup';
                try {
                    $body(function (bool $loud): void {
                        $this->log[] = $loud ? 'LOUD' : 'quiet';
                    });
                } finally {
                    $this->log[] = 'restore';
                }
            }

            public function describe(): string
            {
                return 'the log';
            }
        };
        // Only for the measurement lock, which needs no running bridge
        $playback = new Playback(new BridgeClient($this->directory.'/bridge.sock'));

        return new CountdownPlayer($settings, $chimes, $playback, $speech, interrupt: $interrupt, wait: function (float $seconds) use ($log, $wait): void {
            $log[] = 'wait';
            $this->now += $seconds;
            if (null !== $wait) {
                $wait($seconds);
            }
        }, clock: fn (): float => $this->now, state: $state);
    }

    private function state(): CountdownState
    {
        return new CountdownState($this->directory, fn (): float => $this->now);
    }

    /**
     * @return list<string>
     *
     * @phpstan-impure
     */
    private function log(): array
    {
        return array_values($this->log->getArrayCopy());
    }

    public function testALeadOfZeroPlaysNothingButTheEndChimesStillFollowTheTake(): void
    {
        $player = $this->player(new CountdownSettings(lead: 0, end: true));

        $player->end();
        self::assertSame([], $this->log(), 'no take, no end chimes');
        $player->start();
        self::assertSame([], $this->log());
        self::assertTrue($player->end());
        self::assertSame(['setup', 'LOUD', 'wait', 'LOUD', 'restore'], $this->log());
        // Once per take
        $player->end();
        self::assertCount(5, $this->log());
    }

    public function testTheCountdownIsOneSessionAndTheEndChimesNeedToBeOn(): void
    {
        $player = $this->player(new CountdownSettings(lead: 5));

        $player->start();
        $player->end();

        self::assertSame(['setup', 'LOUD', 'wait', 'quiet', 'wait', 'quiet', 'wait', 'LOUD', 'restore'], $this->log());
    }

    public function testAScriptsEndCallChimesWithoutAStart(): void
    {
        self::assertTrue($this->player(new CountdownSettings(end: true))->end(true));

        self::assertSame(['setup', 'LOUD', 'wait', 'LOUD', 'restore'], $this->log());
    }

    public function testTheTestPlaysTheWholePatternWhileTheLeadIsZeroThenTheEndChimes(): void
    {
        $this->player(new CountdownSettings(lead: 0, gaps: [2, 1], end: true))->test();

        // 3, 1 and 0 s left, then the end chimes in the same session
        self::assertSame(['setup', 'LOUD', 'wait', 'quiet', 'wait', 'LOUD', 'wait', 'LOUD', 'wait', 'LOUD', 'restore'], $this->log());
    }

    public function testTheOverlayCountsDownThenShowsTheTakeRecordingThenItsEnd(): void
    {
        $state = $this->state();
        $seen = [];
        $player = $this->player(new CountdownSettings(lead: 3, gaps: [2, 1], size: 'huge', vibrate: false), state: $state, wait: static function () use ($state, &$seen): void {
            $seen[] = $state->current()['remaining'] ?? null;
        });

        $player->start('take-1', 12.0);

        // 3 s lead, the waits land at 1 and 0 s left
        self::assertSame([1.0, 0.0], $seen);
        $current = $state->current();
        self::assertNotNull($current);
        self::assertSame(['take-1', 'measuring', 12.0, 3, false, true, 'huge', false], [
            $current['name'], $current['phase'], $current['remaining'], $current['lead'], $current['cancelled'], $current['visual'], $current['size'], $current['vibrate'],
        ]);
        $this->now += 5.0;
        self::assertSame(7.0, $state->current()['remaining'] ?? null);

        $player->end();
        self::assertSame(['done', false], [$state->current()['phase'] ?? null, $state->current()['cancelled'] ?? null]);
        $this->now += CountdownState::DONE + 0.1;
        self::assertNull($state->current(), 'the end shows for a few seconds only');
    }

    public function testALeadOfZeroShowsNoOverlay(): void
    {
        $state = $this->state();
        $player = $this->player(new CountdownSettings(lead: 0), state: $state);

        $player->start('take-1', 10.0);

        self::assertNull($state->current());
        self::assertFileDoesNotExist($state->file());
        $player->end();
        self::assertFileDoesNotExist($state->file());
    }

    public function testTheOverlaysCancelStopsTheCountdownBeforeTheTakeAndPutsTheChimesBack(): void
    {
        $state = $this->state();
        $interrupt = new Interrupt();
        $interrupt->watch($state->takeCancel(...));
        // What the default wait does: the editor cancels during the first wait, the wait sees the interrupt
        $player = $this->player(new CountdownSettings(lead: 3, gaps: [2, 1], end: true), state: $state, interrupt: $interrupt, wait: static function () use ($state, $interrupt): void {
            $id = $state->current()['id'] ?? '';
            self::assertTrue($state->cancel($id));
            self::assertTrue($state->current()['cancelling'] ?? false);
            if ($interrupt->triggered()) {
                throw new Interrupted('Interrupted during the countdown.');
            }
        });

        try {
            $player->start('take-1', 10.0);
            self::fail('The take would have started.');
        } catch (Interrupted) {
        }

        self::assertSame(['setup', 'LOUD', 'wait', 'restore'], $this->log());
        self::assertSame(['done', true], [$state->current()['phase'] ?? null, $state->current()['cancelled'] ?? null]);
        self::assertFileDoesNotExist($state->cancelFile(), 'the cancel is used up');
        // A countdown that did not finish starts no take: no end chimes, the overlay stays cancelled
        $player->end();
        self::assertSame(['setup', 'LOUD', 'wait', 'restore'], $this->log());
        self::assertTrue($state->current()['cancelled'] ?? false);
    }

    public function testACountdownThatFailsDropsTheOverlayAtOnce(): void
    {
        $state = $this->state();
        $player = $this->player(new CountdownSettings(lead: 3, gaps: [2, 1]), state: $state, wait: static function (): void {
            throw new \RuntimeException('The bridge is gone.');
        });

        try {
            $player->start('take-1');
            self::fail('The countdown went on.');
        } catch (\RuntimeException $e) {
            self::assertSame('The bridge is gone.', $e->getMessage());
        }

        self::assertNull($state->current());
    }

    public function testAScriptsCountdownStaysRecordingUntilItsEndCall(): void
    {
        $state = $this->state();
        $this->player(new CountdownSettings(lead: 2, gaps: [2]), state: $state)->start('tec-4', null, true);

        $current = $state->current();
        self::assertNotNull($current);
        self::assertSame(['measuring', null], [$current['phase'], $current['remaining']]);
        $this->now += 600.0;
        self::assertSame('measuring', $state->current()['phase'] ?? null, 'a detached run has no process to check');

        // sdwa5-dsp:countdown end, another process with its own player
        $this->player(new CountdownSettings(), state: $state)->end(true);
        self::assertSame('done', $state->current()['phase'] ?? null);
    }

    public function testTheTestShowsTheOverlayToo(): void
    {
        $state = $this->state();
        $phases = [];
        $this->player(new CountdownSettings(lead: 0, gaps: [2, 1]), state: $state, wait: static function () use ($state, &$phases): void {
            $phases[] = $state->current()['phase'] ?? null;
        })->test();

        self::assertSame(['countdown', 'countdown'], $phases);
        self::assertSame(['Countdown test', 'done'], [$state->current()['name'] ?? null, $state->current()['phase'] ?? null]);
    }

    public function testSpeechSaysTheSecondsLeftAndStartButNothingAtTheEnd(): void
    {
        $commands = [];
        $speech = new Speech(['/usr/bin/espeak-ng'], 'plughw:CARD=AMLAUGESOUND,DEV=0', static function (array $command) use (&$commands): Process {
            $commands[] = $command;
            $process = new Process(['true']);
            $process->start();

            return $process;
        });

        $this->player(new CountdownSettings(lead: 3, gaps: [2, 1], end: true), $speech)->test();

        self::assertSame(['3', '1', 'start'], array_column($commands, 4));
        self::assertSame(['sh', '-c', '"$0" --stdout "$1" | aplay -q -D "$2"', '/usr/bin/espeak-ng', '3', 'plughw:CARD=AMLAUGESOUND,DEV=0'], $commands[0]);
        self::assertSame(['/usr/bin/spd-say', '7'], (static function (): array {
            $seen = [];
            (new Speech(['/usr/bin/spd-say'], 'default', static function (array $command) use (&$seen): Process {
                $seen = $command;

                return new Process(['true']);
            }))->say('7');

            return $seen;
        })());
    }

    public function testTheBoardPlaysTheChimeScaledToTheLoudAndTheQuietLevel(): void
    {
        $chime = \dirname(__DIR__, 2).'/tools/home-rig/chime.wav';
        $played = [];
        $board = new BoardChimes('plughw:CARD=AMLAUGESOUND,DEV=0', $chime, $this->directory, 0.0, -6.0, static function (array $command) use (&$played): void {
            $played[] = $command;
        });

        $board->session(static function (\Closure $chime): void {
            $chime(true);
            $chime(false);
        });

        self::assertSame(['aplay', '-q', '-D', 'plughw:CARD=AMLAUGESOUND,DEV=0', $this->directory.'/chime+0.0dB.wav'], $played[0]);
        self::assertSame($this->directory.'/chime-6.0dB.wav', $played[1][4]);
        $peak = static fn (string $file): float => max([0.0, ...array_map(abs(...), WavReader::read($file)['samples'])]);
        self::assertEqualsWithDelta($peak($chime) * 10 ** (-6 / 20), $peak($played[1][4]), 1e-3);
        self::assertSame(2, WavReader::read($played[1][4])['channels']);
    }
}
