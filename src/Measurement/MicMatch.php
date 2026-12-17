<?php

namespace App\Measurement;

/**
 * Calibration curves that bring further mics onto one reference mic, from a take of sdwa5-dsp:measure in which
 * all of them recorded the same noise with their capsules side by side.
 *
 * A point is the further mic's third-octave band minus the reference mic's. sdwa5-dsp:measure subtracts a
 * calibration from the bands, so with --cal=<input>:<file> the further mic reads as the reference mic. A band is
 * left out where either mic reads the floor or lacks it, and, where the take holds transfer functions against
 * the loopback, where either mic's coherence stays below Transfer::PHASE_COHERENCE, because noise then dominates
 * the band. A further mic that the take already corrected with a calibration is refused, because its bands are
 * no longer what the mic records.
 */
final class MicMatch
{
    /**
     * One curve per further mic, by input. A mic with a problem gets no file.
     *
     * @param array<mixed> $take      decoded take JSON of sdwa5-dsp:measure
     * @param int          $reference input of the mic the others are brought onto
     *
     * @return array<int, array{points: list<array{hz: float, label: string, db: float}>, left_out: list<string>, problem: ?string}>
     */
    public static function curves(array $take, int $reference): array
    {
        $channels = self::channels($take);
        if (!isset($channels[$reference])) {
            throw new \InvalidArgumentException(\sprintf('Input %d is not in the take, which holds %s.', $reference, implode(',', array_keys($channels))));
        }
        $loopback = \is_int($take['reference_input'] ?? null) ? $take['reference_input'] : null;
        if ($reference === $loopback) {
            throw new \InvalidArgumentException(\sprintf('Input %d records the reference loopback, not a mic.', $reference));
        }
        $base = self::bands($channels[$reference]);
        $curves = [];
        foreach ($channels as $input => $channel) {
            if ($input === $reference || $input === $loopback) {
                continue;
            }
            $calibration = $channel['calibration'] ?? null;
            if (\is_string($calibration)) {
                $curves[$input] = ['points' => [], 'left_out' => [], 'problem' => \sprintf('The take already corrects input %d with %s. Match from a take without --cal on it.', $input, $calibration)];
                continue;
            }
            $points = $leftOut = [];
            foreach (self::bands($channel) as $label => $band) {
                // PHP turns a numeric label such as "100" into an integer key.
                $label = (string) $label;
                $ref = $base[$label] ?? null;
                if (null === $ref || !self::usable($band) || !self::usable($ref)) {
                    $leftOut[] = $label;
                    continue;
                }
                $points[] = ['hz' => $band['hz'], 'label' => $label, 'db' => round($band['db'] - $ref['db'], 2)];
            }
            $curves[$input] = ['points' => $points, 'left_out' => $leftOut, 'problem' => \count($points) < 2 ? \sprintf('Input %d has fewer than two usable bands.', $input) : null];
        }

        return $curves;
    }

    /**
     * A curve as a calibration file that Calibration::parse reads, one "frequency dB" line per point.
     *
     * @param list<array{hz: float, label: string, db: float}> $points
     * @param list<string>                                     $comments lines written as "* " comments first
     */
    public static function file(array $points, array $comments = []): string
    {
        $lines = array_map(static fn (string $line): string => '* '.$line, $comments);
        foreach ($points as $point) {
            $lines[] = \sprintf('%.1f %.2f', $point['hz'], $point['db']);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param array<mixed> $take
     *
     * @return array<int, array<mixed>>
     */
    private static function channels(array $take): array
    {
        $channels = [];
        foreach (\is_array($take['channels'] ?? null) ? $take['channels'] : [] as $input => $channel) {
            if (\is_array($channel) && preg_match('/^\d+$/', (string) $input)) {
                $channels[(int) $input] = $channel;
            }
        }
        if ([] === $channels) {
            throw new \InvalidArgumentException('The take holds no channels.');
        }

        return $channels;
    }

    /**
     * The bands of one channel by label, each with the coherence of its transfer function where there is one.
     *
     * @param array<mixed> $channel
     *
     * @return array<string, array{hz: float, db: float, coherence: ?float}>
     */
    private static function bands(array $channel): array
    {
        $coherence = [];
        foreach (\is_array($channel['transfer']['bands'] ?? null) ? $channel['transfer']['bands'] : [] as $band) {
            if (\is_array($band) && \is_string($band['label'] ?? null) && is_numeric($band['coherence'] ?? null)) {
                $coherence[$band['label']] = (float) $band['coherence'];
            }
        }
        $bands = [];
        foreach (\is_array($channel['bands'] ?? null) ? $channel['bands'] : [] as $band) {
            if (\is_array($band) && \is_string($band['label'] ?? null) && is_numeric($band['hz'] ?? null) && is_numeric($band['db'] ?? null)) {
                $bands[$band['label']] = ['hz' => (float) $band['hz'], 'db' => (float) $band['db'], 'coherence' => $coherence[$band['label']] ?? null];
            }
        }

        return $bands;
    }

    /**
     * @param array{hz: float, db: float, coherence: ?float} $band
     */
    private static function usable(array $band): bool
    {
        return $band['db'] > Levels::FLOOR && (null === $band['coherence'] || $band['coherence'] >= Transfer::PHASE_COHERENCE);
    }
}
