<?php

namespace App\Measurement;

/**
 * Reads the newest frames of a WAV file that arecord is still writing, without reading the whole file. The
 * size fields of a growing file are not final, so the data runs to the end of the file.
 */
final class WavTail
{
    private const HEADER = 4096;

    /**
     * The newest $frames frames of the given 1-based channels, or null while the file has no data yet. $end is the
     * frame index after the newest frame.
     *
     * @param non-empty-list<int> $channels
     *
     * @return array{rate: int, samples: array<int, list<float>>, end: int}|null
     */
    public static function newest(string $path, int $frames, array $channels): ?array
    {
        clearstatcache(true, $path);
        $size = @filesize($path);
        if (false === $size) {
            return null;
        }
        $file = @fopen($path, 'r');
        if (false === $file) {
            return null;
        }
        try {
            $head = (string) fread($file, self::HEADER);
            $layout = self::layout($head);
            if (null === $layout || $size <= $layout['data']) {
                return null;
            }
            $available = intdiv($size - $layout['data'], $layout['align']);
            $count = min($frames, $available);
            $bytes = $count * $layout['align'];
            if ($bytes < 1) {
                return null;
            }
            fseek($file, $layout['data'] + ($available - $count) * $layout['align']);
            $body = (string) fread($file, $bytes);
        } finally {
            fclose($file);
        }
        $wav = substr($head, 0, $layout['data']).$body;
        $samples = [];
        $rate = 0;
        foreach ($channels as $channel) {
            $read = WavReader::parse($wav, $channel);
            $samples[$channel] = $read['samples'];
            $rate = $read['rate'];
        }

        return ['rate' => $rate, 'samples' => $samples, 'end' => $available];
    }

    /**
     * Frames [$start, $start + $frames) of a finished or growing file as the mono sum of the given 1-based channels,
     * all channels when null, or null when the range lies outside the data. A channel the file lacks throws.
     *
     * @param non-empty-list<int>|null $channels
     *
     * @return array{rate: int, samples: list<float>}|null
     */
    public static function range(string $path, int $start, int $frames, ?array $channels = null): ?array
    {
        clearstatcache(true, $path);
        $size = @filesize($path);
        $file = false === $size || $start < 0 || $frames < 1 ? false : @fopen($path, 'r');
        if (false === $file) {
            return null;
        }
        try {
            $head = (string) fread($file, self::HEADER);
            $layout = self::layout($head);
            if (null === $layout || $layout['data'] + ($start + $frames) * $layout['align'] > $size) {
                return null;
            }
            fseek($file, $layout['data'] + $start * $layout['align']);
            $body = (string) fread($file, max(1, $frames * $layout['align']));
        } finally {
            fclose($file);
        }
        $wav = substr($head, 0, $layout['data']).$body;
        $channels ??= range(1, WavReader::parse($wav, 1)['channels']);
        $first = WavReader::parse($wav, $channels[0]);
        $sum = $first['samples'];
        foreach (\array_slice($channels, 1) as $channel) {
            foreach (WavReader::parse($wav, $channel)['samples'] as $i => $sample) {
                $sum[$i] += $sample;
            }
        }

        return ['rate' => $first['rate'], 'samples' => array_values($sum)];
    }

    /**
     * Start of the data and bytes per frame, or null while the header is incomplete.
     *
     * @return array{data: int, align: int}|null
     */
    private static function layout(string $head): ?array
    {
        if (\strlen($head) < 12 || 'RIFF' !== substr($head, 0, 4) || 'WAVE' !== substr($head, 8, 4)) {
            return null;
        }
        $align = null;
        $offset = 12;
        while ($offset + 8 <= \strlen($head)) {
            $id = substr($head, $offset, 4);
            $size = unpack('V', $head, $offset + 4);
            $size = \is_array($size) ? (int) $size[1] : 0;
            if ('fmt ' === $id && $offset + 22 <= \strlen($head)) {
                $block = unpack('v', $head, $offset + 20);
                $align = \is_array($block) ? (int) $block[1] : null;
            } elseif ('data' === $id) {
                return null === $align || $align < 1 ? null : ['data' => $offset + 8, 'align' => $align];
            }
            $offset += 8 + $size + ($size & 1);
        }

        return null;
    }
}
