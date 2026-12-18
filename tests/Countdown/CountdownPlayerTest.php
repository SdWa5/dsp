<?php

namespace App\Tests\Countdown;

use App\Bridge\BridgeClient;
use App\Countdown\BoardChimes;
use App\Countdown\Chimes;
use App\Countdown\CountdownPlayer;
use App\Countdown\CountdownSettings;
use App\Countdown\Speech;
use App\Measurement\Playback;
use App\Measurement\WavReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * The player with chimes that only log, the board chimes with a logging aplay, and the speech.
 */
final class CountdownPlayerTest extends TestCase
{
    private string $directory;
    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-countdown-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    private function player(CountdownSettings $settings, ?Speech $speech = null): CountdownPlayer
    {
        $log = &$this->log;
        $chimes = new class($log) implements Chimes {
            /** @param list<string> $log */
            public function __construct(private array &$log)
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

        return new CountdownPlayer($settings, $chimes, $playback, $speech, wait: function (float $seconds) use (&$log): void {
            $log[] = 'wait';
        }, clock: static fn (): float => 0.0);
    }

    public function testALeadOfZeroPlaysNothingButTheEndChimesStillFollowTheTake(): void
    {
        $player = $this->player(new CountdownSettings(lead: 0, end: true));

        $player->end();
        self::assertSame([], $this->log, 'no take, no end chimes');
        $player->start();
        self::assertSame([], $this->log);
        self::assertTrue($player->end());
        self::assertSame(['setup', 'LOUD', 'wait', 'LOUD', 'restore'], $this->log);
        // Once per take
        $player->end();
        self::assertCount(5, $this->log);
    }

    public function testTheCountdownIsOneSessionAndTheEndChimesNeedToBeOn(): void
    {
        $player = $this->player(new CountdownSettings(lead: 5));

        $player->start();
        $player->end();

        self::assertSame(['setup', 'LOUD', 'wait', 'quiet', 'wait', 'quiet', 'wait', 'LOUD', 'restore'], $this->log);
    }

    public function testAScriptsEndCallChimesWithoutAStart(): void
    {
        self::assertTrue($this->player(new CountdownSettings(end: true))->end(true));

        self::assertSame(['setup', 'LOUD', 'wait', 'LOUD', 'restore'], $this->log);
    }

    public function testTheTestPlaysTheWholePatternWhileTheLeadIsZeroThenTheEndChimes(): void
    {
        $this->player(new CountdownSettings(lead: 0, gaps: [2, 1], end: true))->test();

        // 3, 1 and 0 s left, then the end chimes in the same session
        self::assertSame(['setup', 'LOUD', 'wait', 'quiet', 'wait', 'LOUD', 'wait', 'LOUD', 'wait', 'LOUD', 'restore'], $this->log);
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
        $peak = static fn (string $file): float => max(array_map(abs(...), WavReader::read($file)['samples']));
        self::assertEqualsWithDelta($peak($chime) * 10 ** (-6 / 20), $peak($played[1][4]), 1e-3);
        self::assertSame(2, WavReader::read($played[1][4])['channels']);
    }
}
