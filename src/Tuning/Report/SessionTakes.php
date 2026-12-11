<?php

namespace App\Tuning\Report;

use App\Measurement\Calibration;
use App\Measurement\Response;
use App\Tuning\RigGeometry;
use App\Tuning\SessionReport;
use App\Tuning\Statistics;
use App\Tuning\TakeContext;

/**
 * The take fixtures, contexts, verification cases, geometry offsets and mic-channel readings of one or more
 * directories, as every ReportSection reads them.
 */
final class SessionTakes
{
    /** @var array<string, array<string, mixed>> raw take JSON by name, in directory and name order */
    public readonly array $takes;

    /** @var array<string, array<string, mixed>> context JSON by take name, see TakeContext */
    public readonly array $contexts;

    /** @var list<array{case: string, plant: string, alignPath: string, verifyPath: string}> */
    public readonly array $cases;

    /** Out2 minus Out1 in samples by the default geometry.json, null without one or without the reading */
    public readonly ?float $geometryOffset;

    /** @var array<string, float|null> tape-measure offset by take name prefix, from geometry-<prefix>.json */
    public readonly array $offsets;

    /** @var array<string, array{bands: list<array{hz: float, coherence: float}>, points: list<array{hz: float, coherence: float}>, segments: int}>|null */
    public readonly ?array $micChannels;

    /** The model's response from the first speaker-spec.txt ("frequency dB" lines), null without one */
    public readonly ?Response $speakerSpec;

    /**
     * @param list<string> $dirs fixture directories with take JSON, geometry.json and mic-channels.json; a
     *                           geometry-<prefix>.json holds the rig of the takes named <prefix>-*, such as
     *                           geometry-p2.json for a second mic position. An optional cases/cases.json
     *                           indexes verification cases and their takes separately from arrival plots. A
     *                           speaker-spec.txt is the reference of the speaker comparison.
     *
     * @throws \InvalidArgumentException when a directory holds no take JSON
     */
    public function __construct(array $dirs)
    {
        $takes = $contexts = $cases = $offsets = [];
        $geometryOffset = $micChannels = $speakerSpec = null;
        foreach ($dirs as $dir) {
            $dir = rtrim($dir, '/');
            $found = 0;
            foreach (glob($dir.'/*.json') ?: [] as $path) {
                $name = basename($path, '.json');
                $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
                if (str_ends_with($path, TakeContext::SUFFIX)) {
                    $contexts[basename($path, TakeContext::SUFFIX)] = $data;
                } elseif ('geometry' === $name) {
                    $geometryOffset ??= self::offset(RigGeometry::fromFile($path));
                } elseif (str_starts_with($name, 'geometry-')) {
                    $offsets[substr($name, \strlen('geometry-'))] ??= self::offset(RigGeometry::fromFile($path));
                } elseif ('mic-channels' === $name) {
                    $micChannels ??= $data;
                } elseif (\is_array($data) && isset($data['shots'])) {
                    $takes[$name] = $data;
                    ++$found;
                }
            }
            if (null === $speakerSpec && is_file($dir.'/speaker-spec.txt')) {
                $speakerSpec = Calibration::read($dir.'/speaker-spec.txt');
            }
            if (0 === $found) {
                throw new \InvalidArgumentException(\sprintf('No take JSON in %s', $dir));
            }

            $caseDir = $dir.'/cases';
            $manifest = $caseDir.'/cases.json';
            if (is_file($manifest)) {
                foreach (json_decode((string) file_get_contents($manifest), true, flags: \JSON_THROW_ON_ERROR) as $case) {
                    $cases[] = [
                        'case' => $case['case'],
                        'plant' => $case['plant'],
                        'alignPath' => $caseDir.'/'.$case['align'].'.json',
                        'verifyPath' => $caseDir.'/'.$case['verify'].'.json',
                    ];
                }
            }
        }
        $this->takes = $takes;
        $this->contexts = $contexts;
        $this->cases = $cases;
        $this->geometryOffset = $geometryOffset;
        $this->offsets = $offsets;
        $this->micChannels = $micChannels;
        $this->speakerSpec = $speakerSpec;
    }

    /**
     * @return list<string> take names matching $pattern, in directory and name order
     */
    public function named(string $pattern): array
    {
        return array_values(array_filter(array_keys($this->takes), static fn (string $n): bool => 1 === preg_match($pattern, $n)));
    }

    /**
     * Whether every named take is present.
     *
     * @param list<string> $names
     */
    public function has(array $names): bool
    {
        return [] === array_diff($names, array_keys($this->takes));
    }

    /**
     * The smoothed |H| of shot $k of each named take over the plot range, one line per take.
     *
     * @param list<string> $names
     *
     * @return list<list<array{float, float}>>
     */
    public function perTake(array $names, int $k, int $perOctave = 12): array
    {
        return array_map(fn (string $name): array => Sections::smoothed($this->takes[$name]['shots'][$k], $perOctave, SessionReport::PLOT_FROM_HZ, SessionReport::PLOT_TO_HZ), $names);
    }

    /**
     * The mean level at 1 to 4 kHz of the Out1+Out2 shot, averaged over takes.
     *
     * @param list<string> $names at least two takes
     */
    public function sumMean(array $names): float
    {
        $mean = array_map(static fn (array $e): array => [$e[0], $e[3]], Statistics::deviation($this->perTake($names, 2)));

        return Sections::bandMean($mean, SessionReport::FROM_HZ, SessionReport::GATE_TO_HZ);
    }

    /**
     * The geometry's Out2 minus Out1 in samples, null when the rig has no such reading yet.
     */
    private static function offset(RigGeometry $geometry): ?float
    {
        foreach ($geometry->derived() as $row) {
            if ('Out1 arrives later than Out2' === $row['name']) {
                return -$row['value'];
            }
        }

        return null;
    }
}
