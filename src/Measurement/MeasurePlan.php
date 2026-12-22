<?php

namespace App\Measurement;

use App\Protocol\Channel;

/**
 * What one take plays, records and analyses, checked before anything talks to the bridge. The messages name the
 * options of sdwa5-dsp:measure.
 */
final readonly class MeasurePlan
{
    private const MIN_SECONDS = 2;

    /** @var non-empty-list<int> inputs of the interface, the reference input among them */
    public array $channels;

    /**
     * @param list<int>|null      $outputs        outputs that play alone, null when every output plays as set
     * @param float               $trim           dB added to every played output except the reference
     * @param int|null            $reference      output that keeps playing untrimmed for the loopback
     * @param string              $signal         see TestTone::parse()
     * @param float               $settle         seconds of tone before the recording
     * @param float               $fade           seconds of fade in and out
     * @param string              $device         ALSA capture device
     * @param non-empty-list<int> $channels       inputs to record and analyse, 1-based
     * @param int|null            $referenceInput input that records the loopback, recorded too when $channels lacks it
     * @param bool                $allowBoost     whether $trim may be positive
     */
    public function __construct(
        public ?array $outputs,
        public float $trim,
        public ?int $reference,
        public string $signal,
        public int $seconds,
        public float $settle,
        public float $fade,
        public string $device,
        array $channels,
        public ?int $referenceInput = null,
        bool $allowBoost = false,
    ) {
        foreach ($outputs ?? [] as $channel) {
            if (!Channel::isOutput($channel)) {
                throw new \InvalidArgumentException(\sprintf('Only outputs play the test tone, got %s.', Channel::label($channel)));
            }
        }
        if ($trim > 0 && !$allowBoost) {
            throw new \InvalidArgumentException('A positive --trim needs --allow-boost.');
        }
        if ($trim < -60 || $trim > 12) {
            throw new \InvalidArgumentException('--trim must be -60..+12 dB.');
        }
        if (null !== $reference && !Channel::isOutput($reference)) {
            throw new \InvalidArgumentException(\sprintf('--reference-output must be an output or none, got %s.', Channel::label($reference)));
        }
        TestTone::parse($signal);
        if ($seconds < self::MIN_SECONDS) {
            throw new \InvalidArgumentException(\sprintf('--seconds must be %d or more, the band analysis needs 1.4 s.', self::MIN_SECONDS));
        }
        if ($settle < 0) {
            throw new \InvalidArgumentException('--settle must not be negative.');
        }
        if ($fade < 0) {
            throw new \InvalidArgumentException('--fade must not be negative.');
        }
        foreach ($channels as $channel) {
            self::input((string) $channel, '--channels');
        }
        if (null !== $referenceInput) {
            self::input((string) $referenceInput, '--reference');
            if ([] === array_diff($channels, [$referenceInput])) {
                throw new \InvalidArgumentException(\sprintf('--reference=%d must be one of at least two recorded channels, got %s.', $referenceInput, implode(',', $channels)));
            }
            $channels[] = $referenceInput;
        }
        $this->channels = array_values(array_unique($channels));
    }

    /**
     * An input of the interface from an option's text.
     */
    public static function input(string $value, string $option): int
    {
        $value = trim($value);
        if (!preg_match('/^\d+$/', $value) || (int) $value < 1 || (int) $value > 64) {
            throw new \InvalidArgumentException(\sprintf('%s takes inputs of the interface from 1, got "%s".', $option, $value));
        }

        return (int) $value;
    }

    /**
     * The recorded inputs without the reference.
     *
     * @return non-empty-list<int>
     */
    public function mics(): array
    {
        $mics = array_values(array_diff($this->channels, [$this->referenceInput]));

        return [] === $mics ? $this->channels : $mics;
    }
}
