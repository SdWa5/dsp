<?php

namespace App\Countdown;

use App\Measurement\WavReader;
use App\Measurement\WavWriter;
use Symfony\Component\Process\Process;

/**
 * Chimes on the board's own ALSA output: tools/home-rig/chime.wav, as tools/hall/countdown.sh plays it on the
 * notebook, scaled to the loud and the quiet level once and kept beside the settings. aplay plays each chime to its
 * end, so the chime takes its own length, ca. 0.66 s.
 */
final class BoardChimes implements Chimes
{
    /** @var \Closure(list<string>): void */
    private readonly \Closure $play;

    /**
     * @param string                              $playback  ALSA device, such as default or plughw:CARD=AMLAUGESOUND,DEV=0
     * @param string                              $chime     the chime at full level
     * @param string                              $directory where the scaled chimes are kept
     * @param (\Closure(list<string>): void)|null $play      runs a command to its end; aplay by default
     */
    public function __construct(
        private readonly string $playback,
        private readonly string $chime,
        private readonly string $directory,
        private readonly float $loud,
        private readonly float $quiet,
        ?\Closure $play = null,
    ) {
        $this->play = $play ?? static function (array $command): void {
            $process = new Process($command);
            $process->setTimeout(10);
            $process->mustRun();
        };
    }

    public function session(\Closure $body): void
    {
        $files = [1 => $this->file($this->loud), 0 => $this->file($this->quiet)];
        $body(function (bool $loud) use ($files): void {
            ($this->play)(['aplay', '-q', '-D', $this->playback, $files[(int) $loud]]);
        });
    }

    public function describe(): string
    {
        return \sprintf('the board output %s', $this->playback);
    }

    /**
     * The chime $db below full level, written on first use and again when the chime file is newer.
     */
    public function file(float $db): string
    {
        $path = \sprintf('%s/chime%+.1fdB.wav', $this->directory, $db);
        if (is_file($path) && filemtime($path) >= filemtime($this->chime)) {
            return $path;
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $this->directory));
        }
        $first = WavReader::read($this->chime);
        $factor = 10 ** ($db / 20);
        $channels = [];
        for ($channel = 1; $channel <= $first['channels']; ++$channel) {
            $samples = 1 === $channel ? $first['samples'] : WavReader::read($this->chime, $channel)['samples'];
            $channels[] = array_map(static fn (float $sample): float => $sample * $factor, $samples);
        }
        WavWriter::write($path, $channels, 16, $first['rate']);

        return $path;
    }
}
