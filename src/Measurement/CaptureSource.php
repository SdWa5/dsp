<?php

namespace App\Measurement;

use Symfony\Component\Process\Process;

/**
 * The capture source of a sound card, the ALSA mixer control "Capture Source" (e.g. Internal Mic, Headset Mic,
 * Front Mic on a laptop's HDA codec), read and set with amixer. It is a setting of the whole card, so every
 * recording on that card hears the chosen source. A device without a card name ("default") or a card without the
 * control has no sources.
 */
class CaptureSource
{
    public const CONTROL = 'Capture Source';

    /**
     * @param \Closure(list<string>): ?string|null $amixer runs amixer with these arguments and returns its output,
     *                                                     null when it fails; tests pass a fake
     */
    public function __construct(private readonly ?\Closure $amixer = null)
    {
    }

    /**
     * The sources of the device's card and the selected one; empty without a card or the control.
     *
     * @return array{sources: list<string>, source: string|null}
     */
    public function get(string $device): array
    {
        $card = self::card($device);
        $output = null === $card ? null : $this->run(['-c', $card, 'cget', 'name='.self::CONTROL]);

        return null === $output ? ['sources' => [], 'source' => null] : self::parse($output);
    }

    /**
     * Selects $source on the device's card; throws InvalidArgumentException for a source the card lacks.
     *
     * @return array{sources: list<string>, source: string|null}
     */
    public function set(string $device, string $source): array
    {
        $card = self::card($device);
        if (null === $card || !\in_array($source, $this->get($device)['sources'], true)) {
            throw new \InvalidArgumentException(\sprintf('"%s" has no capture source "%s".', $device, $source));
        }
        if (null === $this->run(['-c', $card, 'cset', 'name='.self::CONTROL, $source])) {
            throw new \RuntimeException(\sprintf('amixer could not select "%s" on "%s".', $source, $card));
        }

        return $this->get($device);
    }

    /**
     * The card name of an ALSA device such as "plughw:CARD=PCH,DEV=0", null for "default" and the like.
     */
    public static function card(string $device): ?string
    {
        return 1 === preg_match('/(?:^|[:,])CARD=([A-Za-z0-9_-]+)/', $device, $match) ? $match[1] : null;
    }

    /**
     * The items and the selected one of "amixer cget" output of an enumerated control.
     *
     * @return array{sources: list<string>, source: string|null}
     */
    public static function parse(string $output): array
    {
        preg_match_all("/; Item #(\\d+) '([^']*)'/", $output, $items, \PREG_SET_ORDER);
        $sources = [];
        foreach ($items as $item) {
            $sources[(int) $item[1]] = $item[2];
        }
        $selected = 1 === preg_match('/^\s*: values=(\d+)/m', $output, $value) ? (int) $value[1] : null;

        return ['sources' => array_values($sources), 'source' => null === $selected ? null : ($sources[$selected] ?? null)];
    }

    /**
     * @param list<string> $arguments
     */
    private function run(array $arguments): ?string
    {
        if (null !== $this->amixer) {
            return ($this->amixer)($arguments);
        }
        $process = new Process(['amixer', ...$arguments]);
        $process->setTimeout(5);
        $process->run();

        return $process->isSuccessful() ? $process->getOutput() : null;
    }
}
