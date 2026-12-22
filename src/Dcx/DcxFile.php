<?php

namespace App\Dcx;

/**
 * A DCX2496 state as a JSON file: a preset of files/presets/, a backup of a write, or the per-DSP backup of a tuning
 * session.
 */
final class DcxFile
{
    public const FORMAT = 'sdwa5-dsp-dcx2496';

    /**
     * A state from a file of `state --save`, a backup of a set or restore, or a tuning session's per-DSP backup
     * (device.dcx.parts). The hash is checked when the file has one.
     */
    public static function load(string $file): DcxState
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!\is_array($data)) {
            throw new \InvalidArgumentException(\sprintf('Cannot read "%s".', $file));
        }
        $dcx = \is_array($data['parts'] ?? null) ? $data : ($data['device']['dcx'] ?? null);
        $parts = \is_array($dcx) ? ($dcx['parts'] ?? null) : null;
        if (!\is_array($parts) || 2 !== \count($parts) || !ctype_xdigit((string) $parts[0]) || !ctype_xdigit((string) $parts[1])) {
            throw new \InvalidArgumentException(\sprintf('"%s" holds no DCX2496 state.', $file));
        }
        $state = new DcxState((string) hex2bin((string) $parts[0]), (string) hex2bin((string) $parts[1]));
        if (isset($dcx['sha256']) && $dcx['sha256'] !== $state->hash()) {
            throw new \InvalidArgumentException(\sprintf('"%s" is damaged: its hash does not match its parts.', $file));
        }

        return $state;
    }

    public static function save(DcxState $state, Dcx $dcx, string $file): void
    {
        $directory = \dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \InvalidArgumentException(\sprintf('Cannot create "%s".', $directory));
        }
        $saved = [
            'format' => self::FORMAT,
            'time' => date(\DATE_ATOM),
            'port' => $dcx->port()->describe(),
            'id' => $dcx->id(),
            'sha256' => $state->hash(),
            'parts' => [bin2hex($state->part(0)), bin2hex($state->part(1))],
            'values' => $state->toArray(),
        ];
        if (false === @file_put_contents($file, json_encode($saved, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR))) {
            throw new \InvalidArgumentException(\sprintf('Cannot write "%s".', $file));
        }
    }

    /**
     * Refuses a file saved from another device id or port, unless $any. A file without them, such as a tuning
     * session's per-DSP backup, passes. Ports compare by the device they resolve to.
     */
    public static function checkTarget(string $file, Dcx $dcx, bool $any): void
    {
        $data = json_decode((string) file_get_contents($file), true);
        $savedId = \is_array($data) && \is_int($data['id'] ?? null) ? $data['id'] : null;
        $savedPort = \is_array($data) && \is_string($data['port'] ?? null) ? $data['port'] : null;
        $port = $dcx->port()->describe();
        $other = (null !== $savedId && $savedId !== $dcx->id())
            || (null !== $savedPort && TtyPort::lockName($savedPort) !== TtyPort::lockName($port));
        if ($other && !$any) {
            throw new \InvalidArgumentException(\sprintf('"%s" was saved from DCX2496 %s on %s, this is %d on %s. Name its --port and --id, or pass --any-target (on the DCX2496 page: File from another port or device id) to write it here.', $file, $savedId ?? '?', $savedPort ?? '?', $dcx->id(), $port));
        }
    }
}
