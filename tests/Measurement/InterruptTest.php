<?php

namespace App\Tests\Measurement;

use App\Measurement\Interrupt;
use App\Measurement\Interrupted;
use App\Measurement\Playback;
use App\Measurement\TestTone;
use App\Protocol\Commands;
use App\Tests\Support\ScriptedBridge;
use PHPUnit\Framework\TestCase;

final class InterruptTest extends TestCase
{
    /**
     * A closed terminal sends SIGHUP during the recording: the tone goes off and the solo's mutes go back.
     */
    public function testAClosedTerminalPutsTheDeviceBack(): void
    {
        $bridge = new ScriptedBridge();
        $interrupt = new Interrupt();
        pcntl_async_signals(true);
        foreach (Interrupt::signals() as $signal) {
            pcntl_signal($signal, static fn () => $interrupt->trigger());
        }

        try {
            (new Playback($bridge->client(), interrupt: $interrupt))->run(
                [Commands::mute(8, true)],
                new TestTone(TestTone::PINK),
                new TestTone(TestTone::ANALOG),
                [Commands::mute(8, false)],
                0.0,
                static fn (): bool => posix_kill(posix_getpid(), \SIGHUP),
            );
            self::fail('The hang-up must stop the run.');
        } catch (Interrupted) {
            $writes = array_values(array_filter($bridge->log(), static fn (array $request): bool => 'write' === $request['op']));
            self::assertSame([Playback::hex(Commands::testTone(TestTone::ANALOG, 0)), Playback::hex(Commands::mute(8, false))], $writes[1]['frames']);
            self::assertFileDoesNotExist(Playback::restoreFile($bridge->socket));
        } finally {
            foreach (Interrupt::signals() as $signal) {
                pcntl_signal($signal, \SIG_DFL);
            }
            $bridge->stop();
        }
    }
}
