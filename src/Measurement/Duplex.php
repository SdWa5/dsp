<?php

namespace App\Measurement;

use Symfony\Component\Process\Process;

/**
 * Plays a WAV file with aplay while arecord records, for a sound card without a loopback reference.
 *
 * arecord starts first and runs PAD seconds longer than the playback. The two programs start at an unknown
 * offset of some 0.1 s, so a recording holds the playback at an unknown position. Callers measure only
 * differences within one recording, where that offset cancels.
 *
 * Not final, so that the tests can replace run() or the player command.
 */
class Duplex
{
    private const SLICE = 0.1;
    private const PAD = 1.5;

    public function __construct(
        private readonly RecorderFactory $recorders,
        private ?Interrupt $interrupt = null,
    ) {
    }

    /**
     * A copy that stops both programs and throws Interrupted once $interrupt is triggered.
     */
    public function interruptible(Interrupt $interrupt): static
    {
        $copy = clone $this;
        $copy->interrupt = $interrupt;

        return $copy;
    }

    /**
     * Records $channels channels of $captureDevice into $recordPath while $playPath plays on $playbackDevice,
     * and returns $recordPath. The highest channel records the mic, which a following analyzer shows.
     *
     * @param (\Closure(float): void)|null $tick called every 0.1 s during the playback with the elapsed seconds
     */
    public function run(string $playPath, float $playSeconds, string $playbackDevice, string $captureDevice, int $channels, string $recordPath, ?\Closure $tick = null): string
    {
        $recorder = $this->recorders->create($captureDevice, $channels, [$channels]);
        $recording = $recorder->start((int) ceil($playSeconds + self::PAD), $recordPath);
        usleep((int) (1e6 * self::SLICE));
        if (!$recording->isRunning()) {
            // Typically the device is busy, for example while PipeWire still holds the card
            $recorder->check($recording);

            throw new \RuntimeException(\sprintf('arecord on "%s" ended before the playback started.', $captureDevice));
        }
        $player = new Process($this->playCommand($playbackDevice, $playPath));
        $player->setTimeout($playSeconds + 30);
        $player->start();
        $started = microtime(true);
        while ($player->isRunning()) {
            if ($this->interrupt?->triggered()) {
                $player->stop(0);
                $recording->stop(0);

                throw new Interrupted('Interrupted during the recording.');
            }
            if (null !== $tick) {
                $tick(microtime(true) - $started);
            }
            usleep((int) (1e6 * self::SLICE));
        }
        if (!$player->isSuccessful()) {
            $recording->stop(0);

            throw new \RuntimeException(\sprintf('aplay failed on "%s": %s', $playbackDevice, trim($player->getErrorOutput()) ?: 'exit code '.$player->getExitCode()));
        }
        $recording->wait();
        $recorder->check($recording);

        return $recordPath;
    }

    /**
     * The player call.
     *
     * @return list<string>
     */
    protected function playCommand(string $device, string $path): array
    {
        return ['aplay', '-q', '-D', $device, $path];
    }
}
