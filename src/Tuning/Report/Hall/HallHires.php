<?php

namespace App\Tuning\Report\Hall;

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
     * Power average, weighted by overlap in Hz with the original 1/24-octave cells.
     * Coherence stays at the plotted bin's measured value.
     *
     * @return list<array{hz: float, db: float, coherence: float}>
     */
    public function bands(string $set, int $input): array
    {
        $spectrum = $this->sets[$set]['M'.$input] ?? null;
        if (null === $spectrum) {
            return [];
        }
        $halfCell = 10 ** (1 / 160);
        $powers = array_map(static fn (float $db): float => 10 ** ($db / 10), $spectrum['db']);
        $bands = [];
        foreach ($spectrum['hz'] as $i => $hz) {
            if ($hz <= 100) {
                $bands[] = ['hz' => $hz, 'db' => $spectrum['db'][$i], 'coherence' => $spectrum['coherence'][$i]];
                continue;
            }
            $half = 10 ** (0.15 * self::octaves($hz));
            $low = $hz / $half;
            $high = $hz * $half;
            $sum = $weight = 0.0;
            // A 1/3-octave window reaches at most five cells beyond its centre.
            $first = max(0, $i - 5);
            $last = min(\count($powers) - 1, $i + 5);
            for ($j = $first; $j <= $last; ++$j) {
                $centre = $spectrum['hz'][$j];
                $overlap = max(0.0, min($high, $centre * $halfCell) - max($low, $centre / $halfCell));
                $sum += $overlap * $powers[$j];
                $weight += $overlap;
            }
            $bands[] = ['hz' => $hz, 'db' => 10 * log10($sum / $weight), 'coherence' => $spectrum['coherence'][$i]];
        }

        return $bands;
    }

    private static function octaves(float $hz): float
    {
        $decade = max(0.0, min(2.0, log10($hz / 100)));
        $index = min(1, (int) $decade);

        return self::WIDTHS[$index] + ($decade - $index) * (self::WIDTHS[$index + 1] - self::WIDTHS[$index]);
    }
}
