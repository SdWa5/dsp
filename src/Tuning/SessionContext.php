<?php

namespace App\Tuning;

use App\Tuning\Report\Sections;
use Maantje\Charts\Line\Point;

/**
 * The session report's context section: per take in time order the fans, peak temperature and load stored beside
 * it (TakeContext) as charts next to its worst shot SNR and mean coherence, with a flag where the context changed
 * against the session; amp, position and note stay a list.
 */
final class SessionContext
{
    /** Mean fan speed this far off the median of the same day's takes flags a take */
    public const FAN_SHARE = 0.10;

    /** The charts in page order: title and unit per value */
    private const PANELS = [
        'fans' => ['Mean fan speed over the take', 'RPM'],
        'pkg' => ['Peak CPU package temperature over the take', '°C'],
        'load' => ['Load (1 min) after the take', 'load'],
        'snr' => ['Worst shot SNR', 'dB'],
        'coherence' => ['Mean coherence over the shots', 'γ²'],
    ];

    /**
     * @param array<string, array<string, mixed>> $contexts context JSON by take name
     * @param array<string, array<string, mixed>> $takes    take JSON by name, for SNR and coherence
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>}
     */
    public static function section(array $contexts, array $takes = []): array
    {
        $section = [
            'id' => 'context',
            'title' => 'Take context',
            'result' => null,
            'read' => 'One dot per take in time order: mean fan speed and peak CPU package temperature over the take and the load after it, beside the take\'s worst shot SNR (best octave of its weakest shot) and mean coherence over its shots. An orange dot marks a take whose fans ran more than 10 % off the median of that day\'s takes, or that throttled. The list keeps amp, position and note.',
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
        $rows = $names = [];
        $series = array_fill_keys(array_keys(self::PANELS), []);
        $changed = 0;
        foreach ($contexts as $name => $c) {
            $s = $c['thermal_summary'] ?? [];
            $fan = is_numeric($s['fan_rpm'] ?? null) ? (float) $s['fan_rpm'] : null;
            $median = $medians[$day($c)] ?? null;
            $flag = (null !== $fan && null !== $median && abs($fan - $median) > self::FAN_SHARE * $median) || true === ($s['throttled'] ?? false);
            $changed += (int) $flag;
            $values = [
                'fans' => $fan,
                'pkg' => is_numeric($s['pkg_c_max'] ?? null) ? (float) $s['pkg_c_max'] : null,
                'load' => is_numeric($c['after']['load1'] ?? null) ? (float) $c['after']['load1'] : null,
            ] + self::quality($takes[$name] ?? null);
            $color = $flag ? SessionCharts::OUT2 : SessionCharts::OUT1;
            foreach ($values as $key => $value) {
                if (null !== $value) {
                    $series[$key][] = new Point(\count($names), $value, $color, SessionCharts::DOT);
                }
            }
            $names[] = $name;
            $parts = array_filter([
                \is_string($c['amp'] ?? null) ? 'amp '.$c['amp'] : null,
                \is_string($c['position'] ?? null) ? 'position '.$c['position'] : null,
                \is_string($c['note'] ?? null) ? $c['note'] : null,
            ]);
            if ([] !== $parts || $flag) {
                $rows[] = $name.': '.implode(', ', $parts).($flag ? ([] === $parts ? '' : ' — ').'changed' : '');
            }
        }
        $panels = [];
        foreach (self::PANELS as $key => [$title, $unit]) {
            if ([] !== $series[$key]) {
                $panels[] = ['title' => $title, 'svg' => SessionCharts::takeChart($names, [$series[$key]], $unit)];
            }
        }

        return [
            ...$section,
            'list' => $rows,
            'panels' => $panels,
            'result' => \sprintf('%d of %d takes with changed context', $changed, \count($contexts)),
            'legend' => [
                Sections::key(SessionCharts::OUT1, 'take', 'dot'),
                Sections::key(SessionCharts::OUT2, 'take with changed context (fans more than 10 % off the day\'s median, or throttled)', 'dot'),
            ],
        ];
    }

    /**
     * The worst shot SNR (best octave of the weakest shot) and the mean coherence over the shots of a take JSON.
     *
     * @param array<string, mixed>|null $take
     *
     * @return array{snr: float|null, coherence: float|null}
     */
    public static function quality(?array $take): array
    {
        $snr = $coherence = [];
        foreach (\is_array($take['shots'] ?? null) ? $take['shots'] : [] as $shot) {
            $octaves = \is_array($shot['snr'] ?? null) ? array_filter(array_column($shot['snr'], 'db'), is_numeric(...)) : [];
            if ([] !== $octaves) {
                $snr[] = (float) max($octaves);
            }
            if (is_numeric($shot['transfer']['coherence'] ?? null)) {
                $coherence[] = (float) $shot['transfer']['coherence'];
            }
        }

        return [
            'snr' => [] === $snr ? null : min($snr),
            'coherence' => [] === $coherence ? null : array_sum($coherence) / \count($coherence),
        ];
    }
}
