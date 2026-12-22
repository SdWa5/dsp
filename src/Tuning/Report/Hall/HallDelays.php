<?php

namespace App\Tuning\Report\Hall;

/**
 * The delay work of one hall day as tools/hall/delays.py writes it: the 8x8 settings before and after, the arrivals
 * per mic, the sum loss over delay and the third-octave levels, every curve already computed and rounded.
 *
 * The file is delays-<date>.json in a hall fixture directory. The loader checks every key DelaysSection reads and
 * that every curve has one value per point of its axis, so a broken file fails here and not inside a chart.
 */
final class HallDelays
{
    /** The views of the sub/top loss, in drawing order */
    public const TOP_VIEWS = ['20 ms', '30 ms', 'full'];

    /** The sub pair loss curves: SKRAM normal, inverted, and with candidate H's high-pass */
    public const PAIR_CURVES = ['normal', 'inverted', 'highpass'];

    /** The curves of the sub arrivals and of the sub/top envelopes */
    public const SUB_ARRIVALS = ['skram_before', 'flexy_before', 'pair_before', 'skram_after', 'flexy_after', 'pair_after'];
    public const TOP_ARRIVALS = ['subs', 'tops_before', 'tops_after', 'stack_after'];

    /** The curves of the level charts */
    public const PAIR_LEVELS = ['now', 'I', 'N', 'H'];
    public const STACK_LEVELS = ['before_full', 'after_full', 'before_gated', 'after_gated'];

    /**
     * @param array<string, mixed> $data the decoded JSON
     *
     * @throws \UnexpectedValueException when a key is missing or a curve does not match its axis
     */
    public function __construct(public readonly string $path, private readonly array $data)
    {
        $this->check();
    }

    /**
     * The newest delays-*.json of the directories, by name, or null when none holds one.
     *
     * @param list<string> $dirs
     *
     * @throws \UnexpectedValueException when the file is not valid
     * @throws \JsonException            when the file is no JSON
     */
    public static function find(array $dirs): ?self
    {
        $paths = [];
        foreach ($dirs as $dir) {
            array_push($paths, ...(glob(rtrim($dir, '/').'/delays-*.json') ?: []));
        }
        if ([] === $paths) {
            return null;
        }
        usort($paths, static fn (string $a, string $b): int => basename($a) <=> basename($b));

        return self::load((string) end($paths));
    }

    /**
     * @throws \UnexpectedValueException when the file is not valid
     * @throws \JsonException            when the file is no JSON
     */
    public static function load(string $path): self
    {
        $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        if (!\is_array($data)) {
            throw new \UnexpectedValueException(\sprintf('%s holds no JSON object.', $path));
        }

        return new self($path, $data);
    }

    public function date(): string
    {
        return (string) $this->data['date'];
    }

    /**
     * @return list<array{name: string, input: int, spot: string}>
     */
    public function mics(): array
    {
        return array_values(array_map(static fn (array $m): array => ['name' => (string) $m['name'], 'input' => (int) $m['input'], 'spot' => (string) $m['spot']], $this->data['mics']));
    }

    /**
     * A mic's spot, the mic and where it stood: "P3 (M2), 10 m on the axis".
     *
     * @param array{name: string, spot: string, ...} $mic
     */
    public static function title(array $mic): string
    {
        [$spot, $where] = [...explode(', ', $mic['spot'], 2), ''];

        return '' === $spot ? $mic['name'] : $spot.' ('.$mic['name'].')'.('' === $where ? '' : ', '.$where);
    }

    /**
     * The spots and mics in one go, in the order their figures are listed: "P1/P3/P2 (M1/M2/M3)".
     */
    public function spots(): string
    {
        $mics = $this->mics();

        return \sprintf(
            '%s (%s)',
            implode('/', array_map(static fn (array $mic): string => explode(', ', $mic['spot'], 2)[0], $mics)),
            implode('/', array_column($mics, 'name')),
        );
    }

    /**
     * @return list<array{output: string, box: string, delay_before: int, delay_after: int, polarity_before: string, polarity_after: string, change: string, filters: string}>
     */
    public function settings(): array
    {
        return array_values(array_map(static fn (array $s): array => [
            'output' => (string) $s['output'],
            'box' => (string) $s['box'],
            'delay_before' => (int) $s['delay_before'],
            'delay_after' => (int) $s['delay_after'],
            'polarity_before' => (string) $s['polarity_before'],
            'polarity_after' => (string) $s['polarity_after'],
            'change' => (string) $s['change'],
            'filters' => (string) $s['filters'],
        ], $this->data['settings']));
    }

    /** Sample rate of the 8x8 delays in Hz */
    public function rate(): int
    {
        return (int) $this->data['rate'];
    }

    /**
     * One arrival group of a mic as [ms, relative value] curves by name.
     *
     * @param 'subs'|'tops' $group
     *
     * @return array<string, list<array{float, float}>>
     */
    public function arrivals(string $group, string $mic): array
    {
        $time = $this->data['arrivals']['time_ms'];

        return array_map(static fn (array $values): array => self::points($time, $values), $this->data['arrivals'][$group][$mic]);
    }

    /**
     * The sub pair loss of a mic: curves as [ms, dB] by name, best per curve and the marked settings.
     *
     * @return array{curves: array<string, list<array{float, float}>>, best: array<string, array{delay_ms: float, loss_db: float}>, marks: list<array{key: string, curve: string, delay_samples: int, delay_ms: float, loss_db: float}>}
     */
    public function pairLoss(string $mic): array
    {
        $loss = $this->data['pair_loss'];
        $data = $loss['mics'][$mic];

        return [
            'curves' => array_map(static fn (array $values): array => self::points($loss['delay_ms'], $values), $data['curves']),
            'best' => array_map(self::best(...), $data['best']),
            'marks' => array_values(array_map(static fn (array $m): array => ['key' => (string) $m['key'], 'curve' => (string) $m['curve'], 'delay_samples' => (int) $m['delay_samples'], 'delay_ms' => (float) $m['delay_ms'], 'loss_db' => (float) $m['loss_db']], $data['marks'])),
        ];
    }

    /**
     * The sub/top loss of a mic or of 'mean': curves as [ms, dB] by view, best per view and the loss at the marked
     * tops delays per view ("0.0" and "8.0" ms).
     *
     * @return array{curves: array<string, list<array{float, float}>>, best: array<string, array{delay_ms: float, loss_db: float}>, marks: array<string, array<string, float>>}
     */
    public function topLoss(string $mic): array
    {
        $loss = $this->data['top_loss'];
        $data = $loss['mics'][$mic];

        return [
            'curves' => array_map(static fn (array $values): array => self::points($loss['delay_ms'], $values), $data['curves']),
            'best' => array_map(self::best(...), $data['best']),
            'marks' => array_map(static fn (array $byDelay): array => array_map('floatval', $byDelay), $data['marks']),
        ];
    }

    /**
     * The levels of a group per mic as third-octave curves [Hz, dB, coherent] by name; a curve without coherence
     * (computed, not measured) counts as coherent.
     *
     * @param 'pair'|'stack' $group
     *
     * @return array<string, list<array{float, float, bool}>>
     */
    public function levels(string $group, string $mic): array
    {
        $hz = $this->data['levels'][$group]['hz'];

        return array_map(static function (array $row) use ($hz): array {
            $curve = [];
            foreach ($row['db'] as $i => $db) {
                $coherence = $row['coherence'][$i] ?? null;
                $curve[] = [(float) $hz[$i], (float) $db, null === $coherence || (float) $coherence >= HallTakes::COHERENT];
            }

            return $curve;
        }, $this->data['levels'][$group]['mics'][$mic]);
    }

    /**
     * @param array<float|int> $axis
     * @param array<float|int> $values one per point of the axis
     *
     * @return list<array{float, float}>
     */
    private static function points(array $axis, array $values): array
    {
        return array_map(static fn (float|int $x, float|int $y): array => [(float) $x, (float) $y], array_values($axis), array_values($values));
    }

    /**
     * @param array<string, mixed> $best
     *
     * @return array{delay_ms: float, loss_db: float}
     */
    private static function best(array $best): array
    {
        return ['delay_ms' => (float) $best['delay_ms'], 'loss_db' => (float) $best['loss_db']];
    }

    /**
     * @throws \UnexpectedValueException
     */
    private function check(): void
    {
        foreach (['date', 'rate'] as $key) {
            $this->need($this->data, $key, $key);
        }
        $mics = array_column($this->array($this->data, 'mics', 'mics'), 'name');
        if ([] === $mics) {
            throw new \UnexpectedValueException(\sprintf('%s: no mics.', $this->path));
        }
        foreach ($this->array($this->data, 'settings', 'settings') as $i => $row) {
            foreach (['output', 'box', 'delay_before', 'delay_after', 'polarity_before', 'polarity_after', 'change', 'filters'] as $key) {
                $this->need(\is_array($row) ? $row : [], $key, "settings.$i.$key");
            }
        }
        $arrivals = $this->array($this->data, 'arrivals', 'arrivals');
        $time = \count($this->array($arrivals, 'time_ms', 'arrivals.time_ms'));
        foreach (['subs' => self::SUB_ARRIVALS, 'tops' => self::TOP_ARRIVALS] as $group => $names) {
            foreach ($mics as $mic) {
                $this->curves($arrivals, [$group, (string) $mic], $names, $time, "arrivals.$group.$mic");
            }
        }
        foreach (['pair_loss' => self::PAIR_CURVES, 'top_loss' => self::TOP_VIEWS] as $key => $names) {
            $loss = $this->array($this->data, $key, $key);
            $count = \count($this->array($loss, 'delay_ms', "$key.delay_ms"));
            foreach ('top_loss' === $key ? [...$mics, 'mean'] : $mics as $mic) {
                $data = $this->array($this->array($loss, 'mics', "$key.mics"), (string) $mic, "$key.mics.$mic");
                $this->curves($data, ['curves'], $names, $count, "$key.mics.$mic.curves");
                $best = $this->array($data, 'best', "$key.mics.$mic.best");
                foreach ($names as $name) {
                    $this->array($best, $name, "$key.mics.$mic.best.$name");
                }
                $this->array($data, 'marks', "$key.mics.$mic.marks");
            }
        }
        $levels = $this->array($this->data, 'levels', 'levels');
        foreach (['pair' => self::PAIR_LEVELS, 'stack' => self::STACK_LEVELS] as $group => $names) {
            $bands = $this->array($levels, $group, "levels.$group");
            $count = \count($this->array($bands, 'hz', "levels.$group.hz"));
            foreach ($mics as $mic) {
                $rows = $this->array($this->array($bands, 'mics', "levels.$group.mics"), (string) $mic, "levels.$group.mics.$mic");
                foreach ($names as $name) {
                    $where = "levels.$group.mics.$mic.$name";
                    $row = $this->array($rows, $name, $where);
                    $coherence = $row['coherence'] ?? null;
                    if (\count($this->array($row, 'db', "$where.db")) !== $count || (\is_array($coherence) && \count($coherence) !== $count)) {
                        throw new \UnexpectedValueException(\sprintf('%s: %s does not match its %d bands.', $this->path, $where, $count));
                    }
                }
            }
        }
    }

    /**
     * Checks that every named curve under $at exists and has $count values.
     *
     * @param array<array-key, mixed> $data
     * @param list<string>            $at
     * @param list<string>            $names
     *
     * @throws \UnexpectedValueException
     */
    private function curves(array $data, array $at, array $names, int $count, string $where): void
    {
        foreach ($at as $key) {
            $data = $this->array($data, $key, $where);
        }
        foreach ($names as $name) {
            $values = $this->array($data, $name, "$where.$name");
            if (\count($values) !== $count) {
                throw new \UnexpectedValueException(\sprintf('%s: %s.%s has %d values for %d points.', $this->path, $where, $name, \count($values), $count));
            }
        }
    }

    /**
     * The value under $key, which must be present.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws \UnexpectedValueException
     */
    private function need(array $data, string $key, string $where): mixed
    {
        $value = $data[$key] ?? null;
        if (null === $value || \is_bool($value)) {
            throw new \UnexpectedValueException(\sprintf('%s: %s is missing.', $this->path, $where));
        }

        return $value;
    }

    /**
     * The array under $key, which must be present.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     *
     * @throws \UnexpectedValueException
     */
    private function array(array $data, string $key, string $where): array
    {
        $value = $this->need($data, $key, $where);
        if (!\is_array($value)) {
            throw new \UnexpectedValueException(\sprintf('%s: %s is not a list or an object.', $this->path, $where));
        }

        return $value;
    }
}
