<?php

namespace App\Tuning\Report\Hall;

use App\Measurement\Response;

/**
 * @phpstan-type Spectrum array{hz: list<float>, db: list<float>, coherence: list<float>}
 * @phpstan-type Comparison array{offset_db: float|null, max_db: float|null, rms_db: float|null, max_band: string|null, bands: int, finding: bool}
 */
final class HallHires
{
    private const WIDTHS = [1 / 24, 1 / 6, 1 / 3];

    public const READING = 'Lines use variable fractional-octave smoothing of the WAV transfers: 1/24 octave through 100 Hz, 1/6 at 1 kHz and 1/3 at 10 kHz and above. Dots show the original third-octave transfer bands. Source: tools/hall/hires.py.';

    /**
     * @param array<string, array<string, Spectrum>>   $sets
     * @param array<string, array<string, Comparison>> $comparison
     */
    public function __construct(private readonly array $sets, public readonly array $comparison)
    {
    }

    /** @param list<string> $dirs */
    public static function find(array $dirs): ?self
    {
        $paths = [];
        foreach ($dirs as $dir) {
            array_push($paths, ...(glob(rtrim($dir, '/').'/hires-*.json') ?: []));
        }
        usort($paths, static fn (string $a, string $b): int => basename($a) <=> basename($b));
        $path = end($paths);
        if (false === $path) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        if (!isset($data['sets'], $data['comparison']) || !\is_array($data['sets']) || !\is_array($data['comparison'])) {
            throw new \UnexpectedValueException(\sprintf('Invalid hall resolution fixture %s.', $path));
        }

        return new self($data['sets'], $data['comparison']);
    }

    /**
     * The set's WAV transfer of one input as it was measured, 1/24 octave apart.
     *
     * @throws \InvalidArgumentException when the set or its input is missing
     */
    public function curve(string $set, int $input): Response
    {
        $spectrum = $this->sets[$set]['M'.$input] ?? throw new \InvalidArgumentException(\sprintf('No curve of M%d in %s.', $input, $set));

        return new Response($spectrum['hz'], $spectrum['db']);
    }

    /**
     * The set's WAV transfer of one input, smoothed by smooth(); coherence stays at the plotted bin's measured value.
     *
     * @return list<array{hz: float, db: float, coherence: float}>
     */
    public function bands(string $set, int $input): array
    {
        $spectrum = $this->sets[$set]['M'.$input] ?? null;
        if (null === $spectrum) {
            return [];
        }
        $smoothed = self::smooth($spectrum['hz'], $spectrum['db']);

        return array_map(
            static fn (float $hz, float $db, float $coherence): array => ['hz' => $hz, 'db' => $db, 'coherence' => $coherence],
            $spectrum['hz'],
            $smoothed,
            $spectrum['coherence'],
        );
    }

    /**
     * The variable fractional-octave smoothing of READING on a curve at 1/24 octave: 1/24 octave through 100 Hz,
     * widening log-linearly to 1/6 at 1 kHz and 1/3 at 10 kHz and above. Each point is the power average of the
     * 1/24-octave cells its window covers, weighted by their overlap in Hz.
     *
     * @param list<float> $hz ascending, 1/24 octave apart
     * @param list<float> $db one per frequency
     *
     * @return list<float> smoothed dB, one per frequency
     */
    public static function smooth(array $hz, array $db): array
    {
        $halfCell = 10 ** (1 / 160);
        $powers = array_map(static fn (float $value): float => 10 ** ($value / 10), $db);
        $smoothed = [];
        foreach ($hz as $i => $centre) {
            if ($centre <= 100) {
                $smoothed[] = $db[$i];
                continue;
            }
            $half = 10 ** (0.15 * self::octaves($centre));
            $low = $centre / $half;
            $high = $centre * $half;
            $sum = $weight = 0.0;
            // A 1/3-octave window reaches at most five cells beyond its centre.
            $first = max(0, $i - 5);
            $last = min(\count($powers) - 1, $i + 5);
            for ($j = $first; $j <= $last; ++$j) {
                $cell = $hz[$j];
                $overlap = max(0.0, min($high, $cell * $halfCell) - max($low, $cell / $halfCell));
                $sum += $overlap * $powers[$j];
                $weight += $overlap;
            }
            $smoothed[] = 10 * log10($sum / $weight);
        }

        return $smoothed;
    }

    private static function octaves(float $hz): float
    {
        $decade = max(0.0, min(2.0, log10($hz / 100)));
        $index = min(1, (int) $decade);

        return self::WIDTHS[$index] + ($decade - $index) * (self::WIDTHS[$index + 1] - self::WIDTHS[$index]);
    }
}
