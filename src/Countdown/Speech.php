<?php

namespace App\Countdown;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The remaining seconds spoken at each chime, on the board's own output: espeak-ng piped into aplay on the ALSA
 * device of the settings, or spd-say through speech-dispatcher. Every phrase starts at once, so the chimes keep
 * their pace; wait() waits for the phrases still speaking.
 */
final class Speech
{
    /** @var \Closure(list<string>): Process */
    private readonly \Closure $start;
    /** @var list<Process> */
    private array $running = [];

    /**
     * @param non-empty-list<string>                 $engine espeak-ng or spd-say with its path, see engine()
     * @param (\Closure(list<string>): Process)|null $start  starts a command; a Process by default
     */
    public function __construct(
        private readonly array $engine,
        private readonly string $playback,
        ?\Closure $start = null,
    ) {
        $this->start = $start ?? static function (array $command): Process {
            $process = new Process($command);
            $process->setTimeout(30);
            $process->start();

            return $process;
        };
    }

    /**
     * espeak-ng, else spd-say, as the start of a command line; null when neither is installed.
     *
     * @return non-empty-list<string>|null
     */
    public static function engine(): ?array
    {
        $finder = new ExecutableFinder();
        foreach (['espeak-ng', 'spd-say'] as $name) {
            if (null !== $path = $finder->find($name)) {
                return [$path];
            }
        }

        return null;
    }

    /**
     * What a chime says: the seconds left, "start" at the start, nothing for an end chime.
     */
    public static function words(?int $remaining): ?string
    {
        return match (true) {
            null === $remaining => null,
            0 === $remaining => 'start',
            default => (string) $remaining,
        };
    }

    public function say(string $text): void
    {
        $command = 'espeak-ng' === basename($this->engine[0])
            ? ['sh', '-c', '"$0" --stdout "$1" | aplay -q -D "$2"', $this->engine[0], $text, $this->playback]
            : [$this->engine[0], $text];
        $this->running[] = ($this->start)($command);
    }

    /**
     * Waits for every phrase still speaking. A Process that goes out of scope stops its command, so the phrases
     * are kept until here.
     */
    public function wait(): void
    {
        foreach ($this->running as $process) {
            $process->wait();
        }
        $this->running = [];
    }
}
