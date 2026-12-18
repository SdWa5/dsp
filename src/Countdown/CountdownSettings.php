<?php

namespace App\Countdown;

use App\Measurement\TestTone;
use App\Protocol\Channel;

/**
 * The countdown before a take and the chimes after it, as the editor stores them and a command's options override
 * them. Every value is checked when the object is built, so a stored file or a request never yields a bad one.
 *
 * lead:     seconds of countdown before a take, 0 = off
 * gaps:     seconds between the chimes, in order, the last one ending at the start; the hall's 15, 8, 4, 2, 1 by
 *           default, see Countdown::schedule()
 * via:      "pa", the 8x8 test tone on the PA, "board", the chime file on the board's own ALSA output, or "none",
 *           no chimes, only the overlay
 * outputs:  the 8x8 outputs of the PA chime, such as "out1,out2"; empty for every routed and unmuted output
 * trim:     dB added to the gain of each PA output for the loud chime; -30 dB is a guess until a first listen
 * sine:     Hz of the PA chime, one of the test tone's third-octave sines; 1 kHz is a guess as well
 * loud:     dB of the loud chime, against the trim on the PA or the chime file on the board
 * quiet:    dB of the quiet chime, the same way
 * speech:   speak the remaining seconds with espeak-ng or spd-say on the board's own output
 * end:      two loud chimes after the take
 * playback: ALSA device of the board's own output, for "board" and the speech
 * visual:   every open editor page shows the countdown and the take as an overlay (CountdownState)
 * size:     "normal" or "huge" digits of the overlay
 * vibrate:  phones vibrate on the last seconds of the countdown, where the browser offers it
 */
final readonly class CountdownSettings
{
    public const VIA = ['pa', 'board', 'none'];
    public const SIZES = ['normal', 'huge'];
    public const GAPS = [15, 8, 4, 2, 1];
    public const MAX_LEAD = 600;
    public const MAX_GAP = 120;
    public const MAX_GAPS = 20;

    /**
     * @param list<int> $gaps
     */
    public function __construct(
        public int $lead = 0,
        public array $gaps = self::GAPS,
        public string $via = 'pa',
        public string $outputs = '',
        public float $trim = -30.0,
        public int $sine = 1000,
        public float $loud = 0.0,
        public float $quiet = -6.0,
        public bool $speech = false,
        public bool $end = false,
        public string $playback = 'default',
        public bool $visual = true,
        public string $size = 'normal',
        public bool $vibrate = true,
    ) {
        if ($lead < 0 || $lead > self::MAX_LEAD) {
            throw new \InvalidArgumentException(\sprintf('The lead takes 0 to %d seconds, got %d.', self::MAX_LEAD, $lead));
        }
        if ([] === $gaps || \count($gaps) > self::MAX_GAPS || [] !== array_filter($gaps, static fn (int $gap): bool => $gap < 1 || $gap > self::MAX_GAP)) {
            throw new \InvalidArgumentException(\sprintf('The pattern takes 1 to %d gaps of 1 to %d seconds each, such as 15,8,4,2,1.', self::MAX_GAPS, self::MAX_GAP));
        }
        if (!\in_array($via, self::VIA, true)) {
            throw new \InvalidArgumentException(\sprintf('The chimes play on pa, board or none, got "%s".', $via));
        }
        if (!\in_array($size, self::SIZES, true)) {
            throw new \InvalidArgumentException(\sprintf('The overlay is normal or huge, got "%s".', $size));
        }
        self::parseOutputs($outputs);
        if ($trim < -60.0 || $trim > 0.0) {
            throw new \InvalidArgumentException(\sprintf('The chime trim takes -60 to 0 dB, got %s.', $trim));
        }
        TestTone::parse('sine:'.$sine);
        foreach (['loud' => $loud, 'quiet' => $quiet] as $name => $db) {
            if ($db < -40.0 || $db > 0.0) {
                throw new \InvalidArgumentException(\sprintf('The %s chime takes -40 to 0 dB, got %s.', $name, $db));
            }
        }
        if (!preg_match('/^[A-Za-z0-9_:,=.\-]+$/', $playback)) {
            throw new \InvalidArgumentException(\sprintf('The board output is an ALSA device such as default or plughw:CARD=AMLAUGESOUND,DEV=0, got "%s".', $playback));
        }
    }

    /**
     * Settings from stored or sent values. A missing key keeps the value of $base, or the default without one;
     * numbers may come as numeric strings, the gaps as "15,8,4,2,1" and the switches as "true" or "false".
     *
     * @param array<mixed> $values
     */
    public static function fromArray(array $values, ?self $base = null): self
    {
        $base ??= new self();
        $unknown = array_diff(array_keys($values), array_keys($base->toArray()));
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('Unknown countdown setting %s.', implode(', ', $unknown)));
        }

        return new self(
            self::int($values, 'lead', $base->lead),
            self::gaps($values['gaps'] ?? $base->gaps),
            self::string($values, 'via', $base->via),
            self::outputs($values['outputs'] ?? $base->outputs),
            self::float($values, 'trim', $base->trim),
            self::int($values, 'sine', $base->sine),
            self::float($values, 'loud', $base->loud),
            self::float($values, 'quiet', $base->quiet),
            self::bool($values, 'speech', $base->speech),
            self::bool($values, 'end', $base->end),
            self::string($values, 'playback', $base->playback),
            self::bool($values, 'visual', $base->visual),
            self::string($values, 'size', $base->size),
            self::bool($values, 'vibrate', $base->vibrate),
        );
    }

    /**
     * These settings with some values replaced, see fromArray().
     *
     * @param array<mixed> $values
     */
    public function with(array $values): self
    {
        return self::fromArray($values, $this);
    }

    /**
     * @return array{lead: int, gaps: list<int>, via: string, outputs: string, trim: float, sine: int, loud: float, quiet: float, speech: bool, end: bool, playback: string, visual: bool, size: string, vibrate: bool}
     */
    public function toArray(): array
    {
        return [
            'lead' => $this->lead, 'gaps' => $this->gaps, 'via' => $this->via, 'outputs' => $this->outputs, 'trim' => $this->trim,
            'sine' => $this->sine, 'loud' => $this->loud, 'quiet' => $this->quiet, 'speech' => $this->speech, 'end' => $this->end,
            'playback' => $this->playback, 'visual' => $this->visual, 'size' => $this->size, 'vibrate' => $this->vibrate,
        ];
    }

    /**
     * The stored settings, the defaults while none are stored. A file that no longer holds valid settings throws, so
     * a broken file never plays a countdown nobody set.
     */
    public static function load(string $file): self
    {
        $json = @file_get_contents($file);
        if (false === $json) {
            return new self();
        }
        $values = json_decode($json, true);
        if (!\is_array($values)) {
            throw new \RuntimeException(\sprintf('%s holds no countdown settings. Save them again in the editor or delete the file.', $file));
        }
        try {
            return self::fromArray($values);
        } catch (\InvalidArgumentException $e) {
            throw new \RuntimeException(\sprintf('%s: %s Save the settings again in the editor or delete the file.', $file, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Writes through a temporary file and a rename, so a reader never sees half a file.
     */
    public function save(string $file): void
    {
        $directory = \dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $directory));
        }
        $temporary = $file.'.'.getmypid().'.tmp';
        if (false === @file_put_contents($temporary, json_encode($this->toArray(), \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR)) || !@rename($temporary, $file)) {
            @unlink($temporary);

            throw new \RuntimeException(\sprintf('Cannot save the countdown settings to %s.', $file));
        }
    }

    /**
     * How the overlay shows a run, for CountdownState::begin().
     *
     * @return array{visual: bool, size: string, vibrate: bool}
     */
    public function overlay(): array
    {
        return ['visual' => $this->visual, 'size' => $this->size, 'vibrate' => $this->vibrate];
    }

    /**
     * The output channels of the PA chime, null for every routed and unmuted output.
     *
     * @return non-empty-list<int>|null
     */
    public function channels(): ?array
    {
        return self::parseOutputs($this->outputs);
    }

    /**
     * @return non-empty-list<int>|null
     */
    private static function parseOutputs(string $outputs): ?array
    {
        if ('' === $outputs) {
            return null;
        }
        $channels = [];
        foreach (explode(',', $outputs) as $name) {
            $channel = Channel::parse(trim($name));
            if (!Channel::isOutput($channel)) {
                throw new \InvalidArgumentException(\sprintf('The PA chime plays on outputs only, got %s.', Channel::label($channel)));
            }
            $channels[] = $channel;
        }

        return array_values(array_unique($channels));
    }

    /**
     * "Out1, out2" as "out1,out2", "all" and "" as "".
     */
    private static function outputs(mixed $value): string
    {
        if (!\is_string($value)) {
            throw new \InvalidArgumentException('The PA outputs are a comma list such as out1,out2, or empty for every output.');
        }
        $value = strtolower(str_replace(' ', '', $value));
        if ('' === $value || 'all' === $value) {
            return '';
        }
        $channels = self::parseOutputs($value) ?? [];

        return implode(',', array_map(Channel::name(...), $channels));
    }

    /**
     * @return list<int>
     */
    private static function gaps(mixed $value): array
    {
        if (\is_string($value)) {
            $value = '' === trim($value) ? [] : array_map(trim(...), explode(',', $value));
        }
        if (!\is_array($value)) {
            throw new \InvalidArgumentException('The pattern is a list of seconds such as 15,8,4,2,1.');
        }
        $gaps = [];
        foreach ($value as $gap) {
            if (\is_string($gap) && ctype_digit($gap)) {
                $gap = (int) $gap;
            }
            if (!\is_int($gap)) {
                throw new \InvalidArgumentException('The pattern takes whole seconds such as 15,8,4,2,1.');
            }
            $gaps[] = $gap;
        }

        return $gaps;
    }

    /**
     * @param array<mixed> $values
     */
    private static function int(array $values, string $key, int $default): int
    {
        $value = $values[$key] ?? $default;
        if (\is_string($value) && preg_match('/^-?\d+$/', trim($value))) {
            $value = (int) trim($value);
        }
        if (\is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        }

        return \is_int($value) ? $value : throw new \InvalidArgumentException(\sprintf('The countdown setting %s takes a whole number.', $key));
    }

    /**
     * @param array<mixed> $values
     */
    private static function float(array $values, string $key, float $default): float
    {
        $value = $values[$key] ?? $default;

        return is_numeric($value) ? (float) $value : throw new \InvalidArgumentException(\sprintf('The countdown setting %s takes a number.', $key));
    }

    /**
     * @param array<mixed> $values
     */
    private static function bool(array $values, string $key, bool $default): bool
    {
        $value = $values[$key] ?? $default;

        return match ($value) {
            true, 'true', '1', 1, 'on' => true,
            false, 'false', '0', 0, 'off' => false,
            default => throw new \InvalidArgumentException(\sprintf('The countdown setting %s is on or off.', $key)),
        };
    }

    /**
     * @param array<mixed> $values
     */
    private static function string(array $values, string $key, string $default): string
    {
        $value = $values[$key] ?? $default;

        return \is_string($value) ? trim($value) : throw new \InvalidArgumentException(\sprintf('The countdown setting %s takes a text.', $key));
    }
}
