<?php

namespace App\Measurement;

/**
 * Microphone calibration file as REW and the mic vendors write it: one "frequency dB [phase]" pair per
 * line. Header lines such as "Sens Factor =..." and comments are skipped.
 */
final class Calibration
{
    public static function read(string $path): Response
    {
        $text = @file_get_contents($path);
        if (false === $text) {
            throw new \InvalidArgumentException(\sprintf('Cannot read the calibration file "%s".', $path));
        }

        return self::parse($text);
    }

    /**
     * The values of a repeatable --cal option: <file> corrects the first channel, <channel>:<file> the one named.
     *
     * @param array<mixed>        $values
     * @param non-empty-list<int> $channels the recorded inputs of the interface, first mic first
     *
     * @return array<int, array{file: string, curve: Response}> input => file and its curve
     */
    public static function options(array $values, array $channels): array
    {
        $files = [];
        foreach (array_filter($values, 'is_string') as $value) {
            [$channel, $file] = preg_match('/^(\d+):(.+)$/', $value, $m) ? [self::input($m[1]), $m[2]] : [$channels[0], $value];
            $files[$channel] = $file;
        }

        return self::files($files, $channels);
    }

    /**
     * The calibration files of a map input => file, as a rig config keeps them (see RigFactory).
     *
     * @param array<mixed>        $files
     * @param non-empty-list<int> $channels
     *
     * @return array<int, array{file: string, curve: Response}>
     */
    public static function files(array $files, array $channels): array
    {
        $calibrations = [];
        foreach ($files as $channel => $file) {
            $channel = self::input((string) $channel);
            if (!\in_array($channel, $channels, true)) {
                throw new \InvalidArgumentException(\sprintf('--cal names channel %d, which is not recorded.', $channel));
            }
            $calibrations[$channel] = ['file' => (string) $file, 'curve' => self::read((string) $file)];
        }

        return $calibrations;
    }

    private static function input(string $value): int
    {
        $value = trim($value);
        if (!preg_match('/^\d+$/', $value) || (int) $value < 1 || (int) $value > 64) {
            throw new \InvalidArgumentException(\sprintf('--cal takes inputs of the interface from 1, got "%s".', $value));
        }

        return (int) $value;
    }

    public static function parse(string $text): Response
    {
        $points = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*([0-9]+(?:\.[0-9]+)?(?:[eE][-+]?[0-9]+)?)[\s,;]+([-+]?[0-9]+(?:\.[0-9]+)?)/', $line, $m) && (float) $m[1] > 0) {
                $points[(string) (float) $m[1]] = (float) $m[2];
            }
        }
        if (\count($points) < 2) {
            throw new \InvalidArgumentException('The calibration file has fewer than two "frequency dB" lines.');
        }
        ksort($points, \SORT_NUMERIC);

        return new Response(array_map('floatval', array_keys($points)), array_values($points));
    }
}
