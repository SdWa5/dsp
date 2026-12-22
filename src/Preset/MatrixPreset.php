<?php

namespace App\Preset;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Measurement\Playback;
use App\Model\Device;
use App\Protocol\Frame;
use App\Tuning\Settle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes a dump of the 8x8 as the editor's upload does and reads it back. A dump holds no groups, phantom power or
 * test tone, so those stay as they are, and the gain riders stop, since a dump carries none.
 */
final readonly class MatrixPreset
{
    /** Bytes that belong to the unit and not to the preset, beside the header in bytes 0 to 15. */
    private const VOLATILE = [1262, 1264, 1268];
    private const HEADER = 16;
    /** What Device::toArray() names and allFrames() does not write. */
    private const UNWRITTEN = ['raw', 'footer', 'preset_name', 'tone_mode', 'tone_freq'];

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/presets')]
        private string $directory,
    ) {
    }

    /**
     * The dump of the device as it is now, read again and not from the bridge's memory.
     */
    public function read(BridgeClient $bridge): string
    {
        Settle::reread($bridge);
        $hex = $bridge->request('config');
        $dump = \is_string($hex) ? (string) @hex2bin($hex) : '';
        if (!Device::isDump($dump)) {
            throw new BridgeException('The bridge sent no complete configuration.', 502);
        }

        return $dump;
    }

    /**
     * The settings in which two dumps differ, such as outputs.4.gain, or byte offsets where no setting explains them.
     *
     * @return list<string>
     */
    public static function differences(string $wanted, string $found): array
    {
        $wantedBytes = self::masked($wanted);
        $foundBytes = self::masked($found);
        if ($wantedBytes === $foundBytes) {
            return [];
        }
        $wantedValues = self::settings($wanted);
        $foundValues = self::settings($found);
        $paths = [];
        foreach ($wantedValues + $foundValues as $path => $_) {
            if (($wantedValues[$path] ?? null) !== ($foundValues[$path] ?? null)) {
                $paths[] = (string) $path;
            }
        }
        if ([] !== $paths) {
            return $paths;
        }
        $bytes = [];
        for ($i = 0, $length = max(\strlen($wantedBytes), \strlen($foundBytes)); $i < $length; ++$i) {
            if (($wantedBytes[$i] ?? '') !== ($foundBytes[$i] ?? '')) {
                $bytes[] = 'byte '.$i;
            }
        }

        return $bytes;
    }

    /**
     * The differences between a dump and the device, under the measurement lock because reading again would disturb a
     * take.
     *
     * @return list<string>
     */
    public function compare(BridgeClient $bridge, string $dump): array
    {
        Device::fromDump($dump);

        return (new Playback($bridge))->exclusive(fn (): array => self::differences($dump, $this->read($bridge)));
    }

    /**
     * Saves the device to a backup, writes the dump and reads it back. All outputs are muted while it writes and stay
     * muted when it fails.
     *
     * @param string|null $backup set to the backup's file once it is saved, so that a write that fails can name it
     *
     * @return array{backup: string, differences: list<string>} the differences that remain, none when all went well
     */
    public function apply(BridgeClient $bridge, string $dump, ?string &$backup = null): array
    {
        $frames = array_map(static fn (Frame $frame): string => Playback::hex($frame), Device::fromDump($dump)->allFrames());

        return (new Playback($bridge))->exclusive(function () use ($bridge, $dump, $frames, &$backup): array {
            if (file_exists(Playback::restoreFile($bridge->socketPath()))) {
                throw new BridgeException('A measurement was cut off and the device is not put back yet. Put it back first.', 409);
            }
            $backup = $this->save($this->read($bridge));
            // A running rider would go on writing gains between the frames
            $bridge->request('riders', ['riders' => []]);
            $bridge->request('write', ['frames' => $frames]);

            return ['backup' => $backup, 'differences' => self::differences($dump, $this->read($bridge))];
        });
    }

    /**
     * @return list<string> base names, newest first
     */
    public function backups(): array
    {
        $names = array_map(static fn (string $file): string => basename($file, '.bin'), glob($this->directory.'/before-*.bin') ?: []);
        rsort($names, \SORT_NATURAL);

        return array_map(static fn (string $name): string => $name.'.bin', $names);
    }

    /**
     * The file of a name of backups().
     */
    public function backupPath(string $name): string
    {
        if (!\in_array($name, $this->backups(), true)) {
            throw new \InvalidArgumentException(\sprintf('There is no backup "%s".', $name));
        }

        return $this->directory.'/'.$name;
    }

    private function save(string $dump): string
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('Cannot create %s.', $this->directory));
        }
        $base = \sprintf('%s/before-%s', $this->directory, date('Ymd-His'));
        $file = $base.'.bin';
        for ($n = 2; file_exists($file); ++$n) {
            $file = \sprintf('%s-%d.bin', $base, $n);
        }
        if (\strlen($dump) !== @file_put_contents($file, $dump)) {
            throw new \RuntimeException(\sprintf('Cannot write the backup %s, so nothing was sent.', $file));
        }

        return $file;
    }

    private static function masked(string $dump): string
    {
        $dump = str_repeat("\0", self::HEADER).substr($dump, self::HEADER);
        foreach (self::VOLATILE as $offset) {
            if ($offset < \strlen($dump)) {
                $dump[$offset] = "\0";
            }
        }

        return $dump;
    }

    /**
     * @return array<string, mixed> value by path
     */
    private static function settings(string $dump): array
    {
        return self::flat(array_diff_key(Device::fromDump($dump)->toArray(), array_flip(self::UNWRITTEN)));
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function flat(array $values, string $prefix = ''): array
    {
        $flat = [];
        foreach ($values as $key => $value) {
            $flat += \is_array($value) ? self::flat($value, $prefix.$key.'.') : [$prefix.$key => $value];
        }

        return $flat;
    }
}
