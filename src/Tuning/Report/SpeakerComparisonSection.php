<?php

namespace App\Tuning\Report;

use App\Tuning\SessionReport;
use App\Tuning\SpeakerComparison;
use App\Tuning\Statistics;

/**
 * Speaker comparison: same-model speakers against every mic, ranked by how true each is to the model.
 */
final class SpeakerComparisonSection implements ReportSection
{
    /** cmp-<mic>-<n> or cmp-<mic>-<signal>-<n>; each shot of a take plays one speaker */
    public const TAKES = '/^cmp-([a-z0-9]+)(?:-([a-z0-9]+))?-\d+$/';

    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>}
     */
    public function build(SessionTakes $takes): array
    {
        $section = Sections::section(
            'speaker-comparison',
            'Speaker comparison',
            'One row per take: each speaker\'s level at 1 to 4 kHz against the mean of all speakers in that take. The result ranks the speakers, truest to the model first.',
            \sprintf('Takes cmp-<mic>-<n> or cmp-<mic>-<signal>-<n>, one shot per speaker, record with tune take out1 out2 … --save=cmp-headset-1. Per condition (mic, or mic and signal) the 1/12-octave |H| of each speaker is averaged over its takes; the reference is the mean of all speakers in that condition, so the mic\'s own response cancels out. A speaker-spec.txt ("frequency dB" lines, such as a datasheet curve) replaces that mean, level-aligned per condition; it keeps the mic\'s own shape, so it is only true with a flat or calibrated mic. A speaker\'s score is the RMS from %.0f to %.0f Hz of its deviation, averaged over conditions; a ranking needs %d speakers and %d conditions.', SessionReport::FROM_HZ, SessionReport::TO_HZ, SpeakerComparison::MIN_SPEAKERS, SpeakerComparison::MIN_CONDITIONS),
        );
        $byCondition = $rows = [];
        foreach ($takes->named(self::TAKES) as $name) {
            if (1 !== preg_match(self::TAKES, $name, $match)) {
                continue;
            }
            $condition = $match[1].(isset($match[2]) ? ' '.$match[2] : '');
            $curves = [];
            foreach ($takes->takes[$name]['shots'] as $shot) {
                $curves[(string) $shot['label']] = Sections::smoothed($shot, 12);
                $byCondition[$condition][(string) $shot['label']][] = $curves[(string) $shot['label']];
            }
            $levels = array_map(static fn (array $c): float => Sections::bandMean($c, SessionReport::FROM_HZ, SessionReport::GATE_TO_HZ), $curves);
            $mean = array_sum($levels) / \count($levels);
            $rows[] = $name.': '.implode(', ', array_map(static fn (string $s, float $l): string => $s.' '.Sections::signed($l - $mean).' dB', array_keys($levels), $levels));
        }
        if ([] === $rows) {
            return [...$section, 'note' => 'No cmp-* takes in these directories.'];
        }
        $averaged = array_map(static fn (array $bySpeaker): array => array_map(
            static fn (array $lines): array => array_map(static fn (array $e): array => [$e[0], $e[3]], Statistics::deviation($lines)),
            $bySpeaker,
        ), $byCondition);
        $ranking = SpeakerComparison::rank($averaged, $takes->speakerSpec);
        $result = null === $ranking
            ? \sprintf('No ranking yet: %d %s, need %d speakers in %d conditions.', \count($byCondition), 1 === \count($byCondition) ? 'condition' : 'conditions', SpeakerComparison::MIN_SPEAKERS, SpeakerComparison::MIN_CONDITIONS)
            : 'Truest first, RMS deviation from the '.(null === $takes->speakerSpec ? 'speaker average' : 'model spec').': '.implode(', ', array_map(static fn (string $s, float $d): string => \sprintf('%s %.1f dB', $s, $d), array_keys($ranking), $ranking)).'.';

        return [...$section, 'result' => $result, 'list' => $rows];
    }
}
