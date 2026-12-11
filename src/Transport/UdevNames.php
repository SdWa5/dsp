<?php

namespace App\Transport;

/**
 * Stable device names per physical USB port. Every 8x8 has the same VID and PID and hidrawN follows the plug
 * order, so a udev rule links /dev/sdwa5-dsp-<name> to the hidraw node on a given port, keyed by the port's
 * ID_PATH (systemd's path_id builtin, as `udevadm info -q property -n /dev/hidrawN` shows it).
 */
final class UdevNames
{
    public const FILE = '71-sdwa5-dsp-names.rules';
    public const PREFIX = 'sdwa5-dsp-';

    /**
     * The rule file for name => ID_PATH, such as "rack1" => "platform-xhci-hcd.0.auto-usb-0:1.2:1.0".
     *
     * @param array<string, string> $names
     */
    public static function rules(array $names): string
    {
        if ([] === $names) {
            throw new \InvalidArgumentException('Name at least one device as <name>=<ID_PATH or /dev/hidrawN>.');
        }
        $match = \sprintf('SUBSYSTEM=="hidraw", ATTRS{idVendor}=="%04x", ATTRS{idProduct}=="%04x"', HidrawLocator::VENDOR_ID, HidrawLocator::PRODUCT_ID);
        $lines = [
            '# Stable names per USB port for the t.racks 8x8 Matrix, written by bin/console sdwa5-dsp:udev-names.',
            '# Every unit has the same VID/PID and hidrawN follows the plug order; ID_PATH names the physical port.',
            '# Install next to 70-sdwa5-dsp.rules, which grants the access:',
            '#   sudo install -m 644 '.self::FILE.' /etc/udev/rules.d/',
            '#   sudo udevadm control --reload-rules && sudo udevadm trigger',
            $match.', IMPORT{builtin}="path_id"',
        ];
        $seen = [];
        foreach ($names as $name => $path) {
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,30}$/', (string) $name)) {
                throw new \InvalidArgumentException(\sprintf('A name takes a-z, 0-9 and "-", got "%s".', $name));
            }
            if (!preg_match('/^[A-Za-z0-9_.:-]+$/', $path)) {
                throw new \InvalidArgumentException(\sprintf('"%s" is no ID_PATH.', $path));
            }
            if (isset($seen[$path])) {
                throw new \InvalidArgumentException(\sprintf('%s and %s name the same port %s.', $seen[$path], $name, $path));
            }
            $seen[$path] = $name;
            $lines[] = \sprintf('%s, ENV{ID_PATH}=="%s", SYMLINK+="%s%s"', $match, $path, self::PREFIX, $name);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * ID_PATH from the output of `udevadm info -q property`, null when it has none.
     */
    public static function idPath(string $properties): ?string
    {
        return preg_match('/^ID_PATH=(\S+)$/m', $properties, $m) ? $m[1] : null;
    }
}
