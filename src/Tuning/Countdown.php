<?php

namespace App\Tuning;

use App\Measurement\WavWriter;
use App\Protocol\Scale;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The lead before a take, so the person measuring can leave the room and knows when it starts: a chime when the
 * lead begins, then a cue every 10 s and every second of the last 5. A cue is a short beep or the remaining
 * seconds spoken by espeak-ng or spd-say. Cues and the clock are closures, so tests neither play nor wait.
 */
final class Countdown
{
    public const CUES = ['beep', 'speech'];
    /** Seconds before the start that get a cue each, below the 10 s steps */
    public const LAST = 5;

    /**
     * @param \Closure(int, string): void $cue   remaining seconds and "chime" or "count"
     * @param \Closure(int): void         $sleep waits that many seconds
     */
    public function __construct(
        private readonly \Closure $cue,
        private readonly \Closure $sleep,
    ) {
    }

    /**
     * The cues of a lead of $lead seconds, remaining seconds => "chime" or "count", in order.
     *
     * @return array<int, string>
     */
    public static function cues(int $lead): array
    {
        if ($lead <= 0) {
            return [];
        }
        $cues = [$lead => 'chime'];
        for ($remaining = $lead - 1; $remaining >= 1; --$remaining) {
            if (0 === $remaining % 10 || $remaining <= self::LAST) {
                $cues[$remaining] = 'count';
            }
        }

        return $cues;
    }

    /**
     * Counts $lead seconds down and returns when the take should start.
     */
    public function run(int $lead): void
    {
        $cues = self::cues($lead);
        for ($remaining = $lead; $remaining >= 1; --$remaining) {
            if (isset($cues[$remaining])) {
                ($this->cue)($remaining, $cues[$remaining]);
            }
            ($this->sleep)(1);
        }
    }

    /**
     * The cue closure for ALSA $playback: the chime as aplay plays it, a count as a short beep or, for "speech"
     * when espeak-ng or spd-say is installed, the number spoken. Every sound starts without waiting for its end,
     * so the second steps keep their pace.
     *
     * @return \Closure(int, string): void
     */
    public static function player(string $playback, string $chime, string $kind, string $beepFile): \Closure
    {
        if (!\in_array($kind, self::CUES, true)) {
            throw new \InvalidArgumentException(\sprintf('The cue is one of %s, got "%s".', implode(', ', self::CUES), $kind));
        }
        $speaker = 'speech' === $kind ? self::speaker() : null;
        if (null === $speaker && !is_file($beepFile)) {
            self::writeBeep($beepFile);
        }

        return static function (int $remaining, string $what) use ($playback, $chime, $speaker, $beepFile): void {
            $command = match (true) {
                'chime' === $what => ['aplay', '-q', '-D', $playback, $chime],
                null !== $speaker => [...$speaker, (string) $remaining],
                default => ['aplay', '-q', '-D', $playback, $beepFile],
            };
            (new Process($command))->start();
        };
    }

    /**
     * espeak-ng, else spd-say, as the start of a command line; null when neither is installed.
     *
     * @return list<string>|null
     */
    public static function speaker(): ?array
    {
        $finder = new ExecutableFinder();
        if (null !== $espeak = $finder->find('espeak-ng')) {
            return [$espeak];
        }
        if (null !== $spd = $finder->find('spd-say')) {
            return [$spd];
        }

        return null;
    }

    /**
     * A 1 kHz beep of 80 ms at -12 dBFS with 5 ms fades, as a mono WAV.
     */
    public static function writeBeep(string $path): void
    {
        $rate = Scale::SAMPLE_RATE;
        $length = (int) (0.08 * $rate);
        $fade = (int) (0.005 * $rate);
        $amplitude = 10 ** (-12 / 20);
        $samples = [];
        for ($i = 0; $i < $length; ++$i) {
            $gain = min(1.0, $i / $fade, ($length - 1 - $i) / $fade);
            $samples[] = $amplitude * $gain * sin(2 * M_PI * 1000 * $i / $rate);
        }
        WavWriter::write($path, [$samples], 16);
    }
}
