<?php

namespace App\Tuning;

/**
 * The session report's context section: per take in time order the fans, temperatures, load and settings stored
 * beside it (TakeContext), with a flag where the context changed against the session.
 */
final class SessionContext
{
    /** Mean fan speed this far off the median of the same day's takes flags a take */
    public const FAN_SHARE = 0.10;

    /**
     * @param array<string, array<string, mixed>> $contexts context JSON by take name
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    public static function section(array $contexts): array
    {
        $section = [
            'id' => 'context',
            'title' => 'Take context',
            'result' => null,
            'read' => 'One line per take in time order: mean fan speed and peak CPU package temperature over the take, load, amp, position and note. "changed" marks a take whose fans ran more than 10 % off the median of that day\'s takes, or that throttled.',
            'method' => '`tune take` stores a snapshot before and after each take in <take>.context.json; `tune context --thermal` adds the notebook\'s thermal-log samples (every 10 s) of the take\'s time span, from its recording\'s length before its time stamp, or 60 s without the recording.',
            'svg' => null,
            'note' => null,
            'list' => [],
            'legend' => [],
        ];
        if ([] === $contexts) {
            return [...$section, 'note' => 'No take has a context file; run tune context --thermal on the directory.'];
        }
        uasort($contexts, static fn (array $a, array $b): int => strcmp((string) ($a['span']['to'] ?? $a['after']['time'] ?? ''), (string) ($b['span']['to'] ?? $b['after']['time'] ?? '')));
        $day = static fn (array $c): string => substr((string) ($c['span']['to'] ?? $c['after']['time'] ?? ''), 0, 10);
        $fansByDay = [];
        foreach ($contexts as $c) {
            if (is_numeric($c['thermal_summary']['fan_rpm'] ?? null)) {
                $fansByDay[$day($c)][] = (float) $c['thermal_summary']['fan_rpm'];
            }
        }
        $medians = array_map(static function (array $fans): float {
            sort($fans);

            return $fans[intdiv(\count($fans), 2)];
        }, $fansByDay);
        $rows = [];
        $changed = 0;
        foreach ($contexts as $name => $c) {
            $s = $c['thermal_summary'] ?? [];
            $fan = is_numeric($s['fan_rpm'] ?? null) ? (float) $s['fan_rpm'] : null;
            $median = $medians[$day($c)] ?? null;
            $flag = (null !== $fan && null !== $median && abs($fan - $median) > self::FAN_SHARE * $median) || true === ($s['throttled'] ?? false);
            $changed += (int) $flag;
            $parts = array_filter([
                \is_string($c['span']['to'] ?? null) ? substr($c['span']['to'], 0, 16) : null,
                null === $fan ? 'fans unknown' : \sprintf('fans %d RPM', round($fan)),
                is_numeric($s['pkg_c_max'] ?? null) ? \sprintf('pkg max %.0f °C', $s['pkg_c_max']) : null,
                is_numeric($c['after']['load1'] ?? null) ? \sprintf('load %.2f', $c['after']['load1']) : null,
                \is_string($c['amp'] ?? null) ? 'amp '.$c['amp'] : null,
                \is_string($c['position'] ?? null) ? 'position '.$c['position'] : null,
                \is_string($c['note'] ?? null) ? $c['note'] : null,
            ]);
            $rows[] = $name.': '.implode(', ', $parts).($flag ? ' — changed' : '');
        }

        return [...$section, 'list' => $rows, 'result' => \sprintf('%d of %d takes with changed context', $changed, \count($contexts))];
    }
}
