<?php

namespace App\Tuning\Report\Hall;

/**
 * The parameter checks of tools/hall/param_checks.py: per parameter and mic, measured variant sets and the computed
 * sweep as curves at 1/24 octave, with their figures.
 *
 * @phpstan-type Entry array<string, mixed>
 */
final class HallParamChecks
{
    /**
     * @param array<string, array<string, array<string, Entry>>> $parameters parameter → mic (M1 …) → label → entry
     */
    public function __construct(private readonly array $parameters)
    {
    }

    /**
     * The newest param-checks-*.json of the directories by file name, null when there is none.
     *
     * @param list<string> $dirs
     *
     * @throws \UnexpectedValueException when the file is not a parameter → mic → label map
     */
    public static function find(array $dirs): ?self
    {
        $paths = [];
        foreach ($dirs as $dir) {
            array_push($paths, ...(glob(rtrim($dir, '/').'/param-checks-*.json') ?: []));
        }
        usort($paths, static fn (string $a, string $b): int => basename($a) <=> basename($b));
        $path = end($paths);
        if (false === $path) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        if (!\is_array($data)) {
            throw new \UnexpectedValueException(\sprintf('Invalid parameter checks %s.', $path));
        }
        foreach ($data as $parameter => $mics) {
            if (!\is_string($parameter) || !\is_array($mics)) {
                throw new \UnexpectedValueException(\sprintf('Invalid parameter checks %s.', $path));
            }
            foreach ($mics as $mic => $labels) {
                if (!\is_string($mic) || !\is_array($labels) || [] !== array_filter($labels, static fn (mixed $entry): bool => !\is_array($entry))) {
                    throw new \UnexpectedValueException(\sprintf('Invalid parameter checks %s: %s %s.', $path, $parameter, $mic));
                }
            }
        }

        return new self($data);
    }

    /**
     * The labels of a parameter in file order, as the first mic has them.
     *
     * @return list<string>
     */
    public function labels(string $parameter): array
    {
        $mics = $this->parameters[$parameter] ?? [];
        $first = reset($mics);

        return false === $first ? [] : array_map('strval', array_keys($first));
    }

    /**
     * The curve of a label at one mic as [Hz, dB], empty when it has none.
     *
     * @return list<array{float, float}>
     */
    public function curve(string $parameter, string $mic, string $label): array
    {
        $curve = $this->parameters[$parameter][$mic][$label]['curve'] ?? [];

        return \is_array($curve) ? array_values(array_map(static fn (array $p): array => [(float) $p[0], (float) $p[1]], $curve)) : [];
    }

    /**
     * The figures of a label at one mic: every number but the curve, in file order.
     *
     * @return array<string, float>
     */
    public function figures(string $parameter, string $mic, string $label): array
    {
        $entry = $this->parameters[$parameter][$mic][$label] ?? [];
        $figures = [];
        foreach ($entry as $key => $value) {
            if ('curve' !== $key && (\is_int($value) || \is_float($value))) {
                $figures[(string) $key] = (float) $value;
            }
        }

        return $figures;
    }
}
