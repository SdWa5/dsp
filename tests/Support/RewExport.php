<?php

namespace App\Tests\Support;

use App\Tuning\ComplexResponse;

/**
 * Reads the text exports of REW 5.31: an impulse response ("Impulse Response data saved by REW") and a frequency
 * response with phase ("Freq(Hz) SPL(dB) Phase(degrees)"). Comment lines start with "*", header values of the
 * impulse response read "<value> // <label>".
 */
final class RewExport
{
    /**
     * @return array{rate: int, start: float, samples: list<float>}
     */
    public static function impulse(string $path): array
    {
        [$interval, $start, $samples, $data] = [null, null, [], false];
        foreach (self::lines($path) as $line) {
            if (str_starts_with($line, '* Data start')) {
                $data = true;
                continue;
            }
            if (str_starts_with($line, '*')) {
                continue;
            }
            if (!$data && preg_match('#^(\S+)\s*//\s*(.+)$#', $line, $m)) {
                $interval = str_starts_with($m[2], 'Sample interval') ? (float) $m[1] : $interval;
                $start = str_starts_with($m[2], 'Start time') ? (float) $m[1] : $start;
                continue;
            }
            if ($data && is_numeric($line)) {
                $samples[] = (float) $line;
            }
        }
        if (null === $interval || null === $start || [] === $samples) {
            throw new \InvalidArgumentException(\sprintf('%s is no REW impulse response export.', $path));
        }

        return ['rate' => (int) round(1 / $interval), 'start' => $start, 'samples' => $samples];
    }

    /**
     * @return list<array{float, float, float}> Hz, dB, degrees
     */
    public static function frequency(string $path): array
    {
        $points = [];
        foreach (self::lines($path) as $line) {
            if (!str_starts_with($line, '*') && 3 === \count($fields = preg_split('/\s+/', $line) ?: []) && is_numeric($fields[0])) {
                $points[] = [(float) $fields[0], (float) $fields[1], (float) $fields[2]];
            }
        }
        if ([] === $points) {
            throw new \InvalidArgumentException(\sprintf('%s is no REW frequency response export.', $path));
        }

        return $points;
    }

    /**
     * The frequency export as a response, coherence 1 where the export has a point and 0 elsewhere, on the bins k·0.3662 Hz (48 kHz, 131072 points) from
     * 20 Hz to 20 kHz, so exports of different lengths add up. The export's phase already holds the delay to the
     * loopback (checked against the impulse response in RewValidationTest), so exports of one session share
     * one time base.
     */
    public static function response(string $path, int $rate = 48000): ComplexResponse
    {
        $step = $rate / 131072;
        $bins = [];
        foreach (self::frequency($path) as [$hz, $db, $degrees]) {
            $bins[(int) round($hz / $step)] = [$db, $degrees];
        }
        $freqs = $re = $im = $coherence = [];
        for ($k = (int) ceil(20.0 / $step); $k <= (int) floor(20000.0 / $step); ++$k) {
            [$db, $degrees] = $bins[$k] ?? [null, 0.0];
            $magnitude = null === $db ? 0.0 : 10 ** ($db / 20);
            $freqs[] = $k * $step;
            $re[] = $magnitude * cos(deg2rad($degrees));
            $im[] = $magnitude * sin(deg2rad($degrees));
            $coherence[] = null === $db ? 0.0 : 1.0;
        }

        return new ComplexResponse($freqs, $re, $im, $coherence, $rate);
    }

    /**
     * The delay to the loopback that REW notes in the export header, in ms.
     */
    public static function noteDelayMs(string $path): ?float
    {
        foreach (self::lines($path) as $line) {
            if (preg_match('/^\* Note:.*Delay (\d+,\d+|\d+\.\d+) ms/', $line, $m)) {
                return (float) str_replace(',', '.', $m[1]);
            }
            if (!str_starts_with($line, '*')) {
                break;
            }
        }

        return null;
    }

    /**
     * @return \Generator<string>
     */
    private static function lines(string $path): \Generator
    {
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            throw new \InvalidArgumentException(\sprintf('Cannot read %s.', $path));
        }
        try {
            while (false !== ($line = fgets($handle))) {
                yield trim($line);
            }
        } finally {
            fclose($handle);
        }
    }
}
