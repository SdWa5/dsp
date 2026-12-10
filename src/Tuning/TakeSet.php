<?php

namespace App\Tuning;

use App\Measurement\Levels;
use App\Measurement\Polarity;
use App\Measurement\Transfer;

/**
 * The shots of one take with their transfer functions on one time base, see Rig.
 */
final readonly class TakeSet
{
    /**
     * @param non-empty-list<Shot>                    $shots
     * @param non-empty-list<Transfer>                $transfers one per shot
     * @param non-empty-list<Levels>                  $levels    the recorded mic channel per shot
     * @param list<string>                            $warnings
     * @param array<string, string>                   $files     recording, playback and JSON paths
     * @param list<array{hz: float, db: float}>|null  $noise     octave levels of the silent lead, see Snr; null for takes without
     * @param list<list<array{hz: float, db: float}>> $snr       per shot, signal minus noise per octave; empty without noise
     */
    public function __construct(
        public array $shots,
        public array $transfers,
        public array $levels,
        public array $warnings = [],
        public array $files = [],
        public ?array $noise = null,
        public array $snr = [],
    ) {
    }

    /**
     * Delay of shot $k minus that of shot $base in ms, null when one of them has no clear peak.
     */
    public function relativeDelayMs(int $k, int $base = 0): ?float
    {
        $a = $this->transfers[$k]->delayMs();
        $b = $this->transfers[$base]->delayMs();

        return null === $a || null === $b ? null : $a - $b;
    }

    /**
     * A take read back from its JSON (see toArray()). The transfers hold the thinned points instead of every bin,
     * which ComplexResponse and Check take as they are.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $shots = $transfers = $levels = $snr = [];
        $octaves = static fn (mixed $list): array => array_map(
            static fn (array $o): array => ['hz' => (float) $o['hz'], 'db' => (float) $o['db']],
            array_values(array_filter((array) $list, 'is_array')),
        );
        foreach ((array) ($data['shots'] ?? []) as $shot) {
            if (!\is_array($shot) || !\is_array($shot['transfer'] ?? null) || !\is_array($shot['points'] ?? null) || !\is_array($shot['levels'] ?? null)) {
                throw new \InvalidArgumentException('A shot of the take misses its transfer, points or levels.');
            }
            $outputs = array_values(array_filter((array) ($shot['outputs'] ?? []), 'is_int'));
            if ([] === $outputs) {
                throw new \InvalidArgumentException('A shot of the take names no output.');
            }
            $shots[] = new Shot((string) ($shot['label'] ?? ''), $outputs);
            $t = $shot['transfer'];
            $points = array_values(array_filter($shot['points'], 'is_array'));
            $transfers[] = new Transfer(
                (int) ($data['rate'] ?? 48000),
                (int) ($t['lag'] ?? 0),
                isset($t['delay']) ? (float) $t['delay'] : null,
                (float) ($t['aligned'] ?? 0.0),
                Polarity::tryFrom((string) ($t['polarity'] ?? '')) ?? Polarity::Unclear,
                isset($t['peak_phase']) ? (float) $t['peak_phase'] : null,
                (float) ($t['peak_ratio'] ?? 0.0),
                (int) ($t['segments'] ?? 0),
                array_map(static fn (array $p): float => (float) $p[0], $points),
                array_map(static fn (array $p): float => (float) $p[1], $points),
                array_map(static fn (array $p): float => (float) $p[2], $points),
                array_map(static fn (array $p): float => (float) $p[3], $points),
                array_map(static fn (array $b): array => [
                    'hz' => (float) $b['hz'],
                    'label' => (string) $b['label'],
                    'db' => (float) $b['db'],
                    'phase' => isset($b['phase']) ? (float) $b['phase'] : null,
                    'coherence' => (float) $b['coherence'],
                ], array_values(array_filter((array) ($t['bands'] ?? []), 'is_array'))),
                array_values(array_map(strval(...), (array) ($t['warnings'] ?? []))),
                isset($t['onset']) ? (int) $t['onset'] : null,
            );
            $l = $shot['levels'];
            if (\is_array($shot['snr'] ?? null)) {
                $snr[] = $octaves($shot['snr']);
            }
            $levels[] = new Levels((float) ($l['rms'] ?? Levels::FLOOR), (float) ($l['peak'] ?? Levels::FLOOR), (int) ($l['clipped'] ?? 0), (int) ($l['samples'] ?? 0));
        }
        if ([] === $shots) {
            throw new \InvalidArgumentException('The take holds no shot.');
        }

        return new self(
            $shots,
            $transfers,
            $levels,
            array_values(array_map(strval(...), (array) ($data['warnings'] ?? []))),
            array_filter((array) ($data['files'] ?? []), 'is_string'),
            \is_array($data['noise'] ?? null) ? $octaves($data['noise']) : null,
            \count($snr) === \count($shots) ? $snr : [],
        );
    }

    /**
     * @param string $path a take's JSON file
     */
    public static function read(string $path): self
    {
        $data = json_decode((string) @file_get_contents($path), true);
        if (!\is_array($data)) {
            throw new \InvalidArgumentException(\sprintf('%s is no take.', $path));
        }

        return self::fromArray($data);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $shots = [];
        foreach ($this->shots as $k => $shot) {
            $shots[] = [
                'label' => $shot->label,
                'outputs' => $shot->outputs,
                'levels' => $this->levels[$k]->toArray(),
                'relative_delay_ms' => null === ($ms = $this->relativeDelayMs($k)) ? null : round($ms, 4),
                'transfer' => $this->transfers[$k]->toArray(),
                'points' => $this->transfers[$k]->points(),
            ] + (isset($this->snr[$k]) ? ['snr' => $this->snr[$k]] : []);
        }

        return ['rate' => $this->transfers[0]->rate, 'shots' => $shots, 'warnings' => $this->warnings, 'files' => $this->files]
            + (null === $this->noise ? [] : ['noise' => $this->noise]);
    }
}
