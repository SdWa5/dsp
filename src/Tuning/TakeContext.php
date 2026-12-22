<?php

namespace App\Tuning;

/**
 * Everything around a take that may change its result, stored beside the take as <name>.context.json.
 *
 * `tune take` and a take set (MeasureSet) write a live snapshot before and after the take (CPU temperature, load, ALSA
 * mixer) and what the caller knows (amp, positions, note). Fans and temperatures over the take's time span come from the
 * notebook's `thermal-log` journal, which the ddev container cannot read: `tune context` merges an exported journal
 * into the context of every take of a directory, also of takes older than this class.
 */
final class TakeContext
{
    public const SUFFIX = '.context.json';

    /** Seconds before the take's time stamp that a take without its recording is taken to have lasted */
    public const FALLBACK_SECONDS = 60;

    /**
     * A snapshot of the machine now. The CPU temperature is the package's of an Intel CPU, or thermal zone 0, the CPU of
     * the VIM3.
     *
     * @param string $root where /proc and /sys are, for tests
     *
     * @return array{time: string, pkg_c: float|null, load1: float|null}
     */
    public static function snapshot(string $root = ''): array
    {
        $pkg = null;
        foreach (glob($root.'/sys/class/hwmon/hwmon*') ?: [] as $hwmon) {
            if ('coretemp' === trim((string) @file_get_contents($hwmon.'/name'))) {
                $raw = @file_get_contents($hwmon.'/temp1_input');
                $pkg = false === $raw ? null : (int) trim($raw) / 1000.0;
            }
        }
        if (null === $pkg) {
            $raw = @file_get_contents($root.'/sys/class/thermal/thermal_zone0/temp');
            $pkg = false === $raw ? null : (int) trim($raw) / 1000.0;
        }
        $load = @file_get_contents($root.'/proc/loadavg');

        return ['time' => date(\DATE_ATOM), 'pkg_c' => $pkg, 'load1' => false === $load ? null : (float) explode(' ', $load)[0]];
    }

    /**
     * The ALSA mixer state of every card as `alsactl store` writes it, null when alsactl fails.
     */
    public static function mixer(): ?string
    {
        $out = @shell_exec('/usr/sbin/alsactl store -f - 2>/dev/null');

        return \is_string($out) && '' !== $out ? $out : null;
    }

    /**
     * Start and end of a take: its JSON time stamp is written when the recording ends, its length comes from the
     * recording's WAV header (`files.recording` of `tune`, `wav` of `measure`) or FALLBACK_SECONDS.
     *
     * @param array<string, mixed> $take raw take JSON
     * @param string               $dir  the take's directory
     *
     * @return array{from: int, to: int, length: string}|null null for a take without time stamp
     */
    public static function window(array $take, string $dir): ?array
    {
        $to = \is_string($take['time'] ?? null) ? strtotime($take['time']) : false;
        if (false === $to) {
            return null;
        }
        $files = \is_array($take['files'] ?? null) ? $take['files'] : [];
        $recording = $files['recording'] ?? $take['wav'] ?? null;
        $seconds = \is_string($recording) ? self::wavSeconds($dir.'/'.basename($recording)) : null;

        return null === $seconds
            ? ['from' => $to - self::FALLBACK_SECONDS, 'to' => $to, 'length' => 'assumed']
            : ['from' => $to - (int) ceil($seconds), 'to' => $to, 'length' => 'recording'];
    }

    /**
     * Length of a PCM WAV file in seconds, null when it is missing or no WAV.
     */
    public static function wavSeconds(string $path): ?float
    {
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            return null;
        }
        $header = (string) fread($handle, 4096);
        fclose($handle);
        $fmt = strpos($header, 'fmt ');
        $data = strpos($header, 'data');
        if (!str_starts_with($header, 'RIFF') || false === $fmt || false === $data) {
            return null;
        }
        $byteRate = unpack('V', substr($header, $fmt + 16, 4))[1] ?? 0;
        $size = filesize($path) - $data - 8;

        return $byteRate > 0 && $size > 0 ? $size / $byteRate : null;
    }

    /**
     * The `thermal-log` samples within [from − 10 s, to + 10 s], so a short take still gets the samples around it.
     *
     * @param string $journal `journalctl -u thermal-log -o short-iso` output
     *
     * @return list<array<string, float|string>> one per sample, with its time and every key=value of the line
     */
    public static function thermal(string $journal, int $from, int $to): array
    {
        $samples = [];
        foreach (explode("\n", $journal) as $line) {
            if (!preg_match('/^(\S+) \S+ thermal-log\[\d+\]: (.*pkg_c=.*)$/', $line, $m)) {
                continue;
            }
            $time = strtotime($m[1]);
            if (false === $time || $time < $from - 10 || $time > $to + 10) {
                continue;
            }
            $sample = ['time' => date(\DATE_ATOM, $time)];
            foreach (explode(' ', $m[2]) as $pair) {
                [$key, $value] = explode('=', $pair, 2) + [1 => ''];
                $sample[$key] = is_numeric($value) ? (float) $value : $value;
            }
            $samples[] = $sample;
        }

        return $samples;
    }

    /**
     * Mean fan speed, peak package temperature and whether it throttled, over the samples.
     *
     * @param list<array<string, float|string>> $samples
     *
     * @return array{fan_rpm: float|null, pkg_c_max: float|null, throttled: bool}
     */
    public static function summary(array $samples): array
    {
        $fans = $pkg = [];
        $throttled = false;
        foreach ($samples as $s) {
            foreach (['fan1_rpm', 'fan2_rpm'] as $key) {
                if (\is_float($s[$key] ?? null)) {
                    $fans[] = $s[$key];
                }
            }
            if (\is_float($s['pkg_c'] ?? null)) {
                $pkg[] = $s['pkg_c'];
            }
            $throttled = $throttled || (\is_string($s['limit'] ?? null) && '-' !== $s['limit']);
        }

        return ['fan_rpm' => [] === $fans ? null : array_sum($fans) / \count($fans), 'pkg_c_max' => [] === $pkg ? null : max($pkg), 'throttled' => $throttled];
    }

    /**
     * Merges $values into the context file of the take $json, keeping what it held.
     *
     * @param array<string, mixed> $values
     */
    public static function merge(string $json, array $values): string
    {
        $path = self::path($json);
        $old = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
        file_put_contents($path, json_encode($values + (\is_array($old) ? $old : []), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n");

        return $path;
    }

    /**
     * The context file of the take JSON $json.
     */
    public static function path(string $json): string
    {
        return preg_replace('/\.json$/', '', $json).self::SUFFIX;
    }
}
