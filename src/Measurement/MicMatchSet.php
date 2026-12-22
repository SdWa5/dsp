<?php

namespace App\Measurement;

/**
 * The calibration curves (MicMatch) of several matching takes: whether they agree, and their files.
 */
final class MicMatchSet
{
    /**
     * Per further mic the largest difference between two takes in a band that all of them have. "points" are the curve
     * of the first take, "left_out" the bands that a take lacks.
     *
     * @param list<array<mixed>> $takes    decoded take JSONs, see MicMatch::curves()
     * @param int                $relative input of the mic the others are brought onto
     * @param float              $limit    dB
     *
     * @return array<int, array{spread: float, band: string, accepted: bool, points: list<array{hz: float, label: string, db: float}>, left_out: list<string>, problem: string|null}>
     */
    public static function agreement(array $takes, int $relative, float $limit = 1.0): array
    {
        if (\count($takes) < 2) {
            throw new \InvalidArgumentException('Two takes are needed to compare them.');
        }
        $curves = array_map(static fn (array $take): array => MicMatch::curves($take, $relative), $takes);
        if ([] === $curves[0]) {
            throw new \InvalidArgumentException(\sprintf('The takes hold no mic besides input %d.', $relative));
        }
        $result = [];
        foreach ($curves[0] as $mic => $first) {
            $values = $leftOut = [];
            $problem = null;
            foreach ($curves as $n => $curve) {
                $problem ??= isset($curve[$mic]) ? $curve[$mic]['problem'] : \sprintf('Take %d lacks input %d.', $n + 1, $mic);
                foreach ($curve[$mic]['points'] ?? [] as $point) {
                    $values[$point['label']][] = $point['db'];
                }
                $leftOut = [...$leftOut, ...$curve[$mic]['left_out'] ?? []];
            }
            $spread = 0.0;
            $band = '';
            foreach ($values as $label => $levels) {
                if (\count($levels) === \count($takes) && max($levels) - min($levels) >= $spread) {
                    $spread = round(max($levels) - min($levels), 2);
                    $band = (string) $label;
                }
            }
            if ('' === $band) {
                $problem ??= \sprintf('Input %d has no band that every take holds.', $mic);
            }
            $result[$mic] = [
                'spread' => $spread,
                'band' => $band,
                'accepted' => null === $problem && $spread <= $limit,
                'points' => $first['points'],
                'left_out' => array_values(array_unique($leftOut)),
                'problem' => $problem,
            ];
        }

        return $result;
    }

    /**
     * Writes <take>-in<mic>.txt for every mic of every take that has no problem, read only. An existing file is refused
     * before the first write, because takes corrected with it name it.
     *
     * @param array<string, array{source: string, curves: array<int, array{points: list<array{hz: float, label: string, db: float}>, problem: string|null, ...}>}> $takes     by the name of the take, with the file it came from
     * @param string                                                                                                                                               $directory as the files name it, inside $root
     *
     * @return array<string, array<int, string>> file by take and mic, below $directory
     */
    public static function save(array $takes, int $relative, string $directory, string $root = ''): array
    {
        $files = $contents = [];
        foreach ($takes as $name => ['source' => $source, 'curves' => $curves]) {
            foreach ($curves as $mic => ['points' => $points, 'problem' => $problem]) {
                if (null !== $problem) {
                    continue;
                }
                $file = \sprintf('%s/%s-in%d.txt', $directory, $name, $mic);
                if (file_exists($root.$file)) {
                    throw new \InvalidArgumentException(\sprintf('%s exists already. A calibration file is never overwritten.', $file));
                }
                $files[$name][$mic] = $file;
                $contents[$file] = MicMatch::file($points, [
                    \sprintf('sdwa5-dsp:mic-match: input %d onto input %d, from %s', $mic, $relative, $source),
                    \sprintf('Use with sdwa5-dsp:measure --cal=%d:%s', $mic, $file),
                ]);
            }
        }
        if (!is_dir($root.$directory) && !@mkdir($root.$directory, 0o775, true) && !is_dir($root.$directory)) {
            throw new \RuntimeException(\sprintf('Cannot create %s.', $directory));
        }
        foreach ($contents as $file => $content) {
            if (\strlen($content) !== @file_put_contents($root.$file, $content) || !@chmod($root.$file, 0o444)) {
                throw new \RuntimeException(\sprintf('Cannot write %s.', $file));
            }
        }

        return $files;
    }
}
