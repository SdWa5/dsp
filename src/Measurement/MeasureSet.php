<?php

namespace App\Measurement;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Countdown\CountdownPlayer;
use App\Preset\MatrixPreset;
use App\Tuning\TakeContext;

/**
 * Several takes of one MeasurePlan under one name and whether they agree (Agreement), for sdwa5-dsp:measure --repeats
 * and the Event page. A set <name> leaves the 8x8 before it as <name>-8x8.bin, <name>-r1.wav, .json and .context.json
 * per take, and <name>.set.json with the verdict. Nothing is overwritten or deleted, a bad set is flagged.
 */
final readonly class MeasureSet
{
    public const REPEATS = 3;
    private const MAX_REPEATS = 10;
    private const SUFFIX = '.set.json';
    /** Changed settings an error names before it counts the rest */
    private const NAMED = 6;
    /** Bytes of a sample in a recording */
    private const BYTES = 4;
    private const RATE = 48000;

    public function __construct(private Measurer $measurer, private MatrixPreset $matrix)
    {
    }

    /**
     * Seconds a set takes without its countdown on the board, where the analysis lasts as long as the recording.
     */
    public static function seconds(MeasurePlan $plan, int $repeats): float
    {
        return $repeats * (2 * $plan->seconds + $plan->settle);
    }

    /**
     * Counts down once and takes the set under one measurement lock. What is wrong before the first take throws and
     * leaves no file. A set that ends early, by a cancel, an error or an 8x8 that changed, keeps its takes and answers
     * with "error" and without a verdict.
     *
     * @param array<int, array{file: string, curve: Response}> $calibrations
     * @param array<string, mixed>                             $context      stored with every take; its "note" is the set's
     * @param (\Closure(string): void)|null                    $progress     gets a line per take
     *
     * @return array<string, mixed> the content of <name>.set.json
     */
    public function run(BridgeClient $bridge, MeasurePlan $plan, string $directory, string $set, int $repeats, ?string $reason, array $calibrations, array $context, ?CountdownPlayer $countdown = null, ?Interrupt $interrupt = null, ?\Closure $progress = null): array
    {
        $reason = trim((string) $reason);
        self::check($plan, $directory, $set, $repeats, $reason);
        if (file_exists(Playback::restoreFile($bridge->socketPath()))) {
            throw new BridgeException('A measurement was cut off and the device is not put back yet. Put it back first.', 409);
        }
        $result = [
            'set' => $set,
            'time' => date(\DATE_ATOM),
            'takes' => [],
            'repeats' => $repeats,
            'seconds' => $plan->seconds,
            'reason' => '' === $reason ? null : $reason,
            'agreement' => null,
            'warnings' => [],
            'flag' => null,
            'note' => \is_string($context['note'] ?? null) ? $context['note'] : '',
        ];
        $playback = new Playback($bridge, interrupt: $interrupt, quiet: Playback::QUIET);
        try {
            $countdown?->start($set, self::seconds($plan, $repeats));

            return $playback->exclusive(function () use ($playback, $bridge, $plan, $directory, $set, $repeats, $calibrations, $context, $progress, $result): array {
                $before = $this->matrix->read($bridge);
                self::write($directory.'/'.$set.'-8x8.bin', $before);
                $takes = [];
                try {
                    for ($n = 1; $n <= $repeats; ++$n) {
                        if (null !== $progress) {
                            $progress(\sprintf('Take %d of %d, %d s from %s…', $n, $repeats, $plan->seconds, $plan->device));
                        }
                        ['json' => $takes[], 'warnings' => $warnings] = $this->take($playback, $bridge, $plan, $directory.'/'.$set.'-r'.$n, $calibrations, $context);
                        $result['takes'][] = $set.'-r'.$n;
                        $result['warnings'] = array_values(array_unique([...$result['warnings'], ...$warnings]));
                        $changed = MatrixPreset::differences($before, $this->matrix->read($bridge));
                        if ([] !== $changed) {
                            $more = \count($changed) - self::NAMED;
                            throw new \RuntimeException(\sprintf('The 8x8 changed during take %d: %s%s.', $n, implode(', ', \array_slice($changed, 0, self::NAMED)), $more > 0 ? \sprintf(' and %d more', $more) : ''));
                        }
                    }
                    if (null !== $plan->referenceInput && $repeats > 1) {
                        $result['agreement'] = Agreement::of($takes);
                    }
                } catch (\RuntimeException|\InvalidArgumentException|\LengthException|\JsonException $e) {
                    $result['error'] = $e->getMessage();
                }
                self::write($directory.'/'.$set.self::SUFFIX, self::encode($result));

                return $result;
            });
        } finally {
            $countdown?->end();
        }
    }

    /**
     * What a person reads: the verdict of Agreement::text(), or why there is none.
     *
     * @param array<string, mixed> $set of run()
     */
    public static function verdict(array $set): string
    {
        return match (true) {
            \is_string($set['error'] ?? null) => \sprintf('ended after %d of %d takes: %s', \count($set['takes']), $set['repeats'], $set['error']),
            null === $set['agreement'] => 'not compared',
            default => Agreement::text($set['agreement']),
        };
    }

    /**
     * The sets of a directory, newest first. One without a .set.json, as from single takes named -r1, -r2, is built from
     * its takes.
     *
     * @return list<array<string, mixed>> as run() returns them
     */
    public static function all(string $directory): array
    {
        $sets = $takes = [];
        foreach (is_dir($directory) ? scandir($directory) ?: [] : [] as $file) {
            if (str_ends_with($file, self::SUFFIX)) {
                $set = self::decode($directory.'/'.$file);
                if (null !== $set) {
                    $sets[basename($file, self::SUFFIX)] = $set;
                }
            } elseif (preg_match('/^(.+)-r\d+\.json$/D', $file, $match)) {
                $takes[$match[1]][] = basename($file, '.json');
            }
        }
        foreach (array_diff_key($takes, $sets) as $name => $names) {
            natsort($names);
            $sets[$name] = self::stored($directory, (string) $name, array_values($names));
        }
        $sets = array_values(array_filter($sets));
        usort($sets, static fn (array $a, array $b): int => (int) strtotime((string) $b['time']) <=> (int) strtotime((string) $a['time']) ?: strnatcmp((string) $a['set'], (string) $b['set']));

        return $sets;
    }

    /**
     * The names of the sets of a directory without the bad ones and those that ended early, for a choice.
     *
     * @return list<string>
     */
    public static function names(string $directory): array
    {
        $names = [];
        foreach (is_dir($directory) ? scandir($directory) ?: [] : [] as $file) {
            if (preg_match('/^(.+)-r\d+\.json$/D', $file, $match)) {
                $names[$match[1]] = true;
            }
        }
        $names = array_filter(array_map(strval(...), array_keys($names)), static fn (string $name): bool => !self::unusable(self::decode($directory.'/'.$name.self::SUFFIX)));
        natsort($names);

        return array_values($names);
    }

    /**
     * The takes of a set to calculate with. A bad set and one that ended early are refused.
     *
     * @return non-empty-array<string, array<mixed>> by name, in take order
     */
    public static function takes(string $directory, string $name): array
    {
        $files = '' === $name || basename($name) !== $name ? [] : array_filter(scandir($directory) ?: [], static fn (string $file): bool => 1 === preg_match('/^'.preg_quote($name, '/').'-r\d+\.json$/D', $file));
        if ([] === $files) {
            throw new \InvalidArgumentException(\sprintf('There is no set "%s".', $name));
        }
        if (self::unusable(self::decode($directory.'/'.$name.self::SUFFIX))) {
            throw new \InvalidArgumentException(\sprintf('The set "%s" is flagged bad or ended early.', $name));
        }
        natsort($files);
        $takes = [];
        foreach ($files as $file) {
            $take = self::decode($directory.'/'.$file);
            if (!\is_array($take['channels'] ?? null)) {
                throw new \RuntimeException(\sprintf('Cannot read %s.', $file));
            }
            $takes[basename($file, '.json')] = $take;
        }

        return $takes;
    }

    /**
     * @param array<string, mixed>|null $set null for takes without a .set.json
     */
    private static function unusable(?array $set): bool
    {
        return isset($set['error']) || 'bad' === ($set['flag'] ?? null);
    }

    /**
     * Marks a set as bad, or with null takes the mark back. A note joins the one the set has.
     *
     * @return array<string, mixed> the set
     */
    public static function flag(string $directory, string $name, ?string $flag, string $note): array
    {
        if (null !== $flag && 'bad' !== $flag) {
            throw new \InvalidArgumentException('A set is flagged "bad" or not at all.');
        }
        foreach (self::all($directory) as $set) {
            if ($name === $set['set']) {
                $set['flag'] = $flag;
                $set['note'] = implode('; ', array_filter([(string) $set['note'], trim($note)], static fn (string $text): bool => '' !== $text));
                self::write($directory.'/'.$name.self::SUFFIX, self::encode($set), true);

                return $set;
            }
        }

        throw new \InvalidArgumentException(\sprintf('There is no set "%s".', $name));
    }

    private static function check(MeasurePlan $plan, string $directory, string $set, int $repeats, string $reason): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/D', $set)) {
            throw new \InvalidArgumentException('A set is named with lower case letters, digits and hyphens, such as stack-before.');
        }
        if ($repeats < 1 || $repeats > self::MAX_REPEATS) {
            throw new \InvalidArgumentException(\sprintf('A set has 1 to %d takes.', self::MAX_REPEATS));
        }
        if ($repeats < self::REPEATS && '' === $reason) {
            throw new \InvalidArgumentException(\sprintf('Fewer than %d takes need a reason.', self::REPEATS));
        }
        if ($plan->trim > 0) {
            throw new \InvalidArgumentException('A set takes no positive trim.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException(\sprintf('Cannot create "%s".', $directory));
        }
        foreach (scandir($directory) ?: [] as $file) {
            if ($file === $set.'-8x8.bin' || $file === $set.self::SUFFIX || preg_match('/^'.$set.'-r\d+\./', $file)) {
                throw new \InvalidArgumentException(\sprintf('%s exists already. Choose another name for the set.', $file));
            }
        }
        $needed = 1.2 * $repeats * ($plan->seconds + 1) * self::RATE * self::BYTES * max($plan->channels);
        $free = @disk_free_space($directory);
        if (false !== $free && $free < $needed) {
            throw new \RuntimeException(\sprintf('The set needs %d MB, %s has %d MB free.', (int) ceil($needed / 1e6), $directory, (int) ($free / 1e6)));
        }
    }

    /**
     * @param array<int, array{file: string, curve: Response}> $calibrations
     * @param array<string, mixed>                             $context
     *
     * @return array{json: array<string, mixed>, warnings: list<string>}
     */
    private function take(Playback $playback, BridgeClient $bridge, MeasurePlan $plan, string $base, array $calibrations, array $context): array
    {
        $before = TakeContext::snapshot();
        $meta = $this->measurer->take($playback, $bridge, $plan, $base.'.wav');
        $after = TakeContext::snapshot();
        // The recording's context is kept even when its analysis fails
        TakeContext::merge($base.'.json', $context + ['before' => $before, 'after' => $after, 'mixer' => TakeContext::mixer()]);
        $analysed = $this->measurer->analyse($base.'.wav', $plan, $calibrations);
        $json = Measurer::json($base.'.wav', $meta, $analysed, $calibrations, null, $plan->referenceInput);
        self::write($base.'.json', self::encode($json));
        $warnings = \is_array($meta['warnings']) ? array_values(array_filter($meta['warnings'], \is_string(...))) : [];
        if (null !== $analysed['warning']) {
            $warnings[] = $analysed['warning'];
        }
        foreach ($analysed['analysis'] as $input => ['levels' => $levels]) {
            if (0 !== $levels->clipped) {
                $warnings[] = \sprintf('Input %d clipped in %s. Lower its gain or press PAD.', $input, basename($base));
            }
        }

        return ['json' => $json, 'warnings' => $warnings];
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, mixed>|null
     */
    private static function stored(string $directory, string $set, array $names): ?array
    {
        $takes = array_values(array_filter(array_map(static fn (string $name): ?array => self::decode($directory.'/'.$name.'.json'), $names), static fn (?array $take): bool => isset($take['channels'])));
        if ([] === $takes) {
            return null;
        }
        try {
            $agreement = Agreement::of($takes);
        } catch (\InvalidArgumentException) {
            $agreement = null;
        }

        return [
            'set' => $set,
            'time' => $takes[0]['time'] ?? '',
            'takes' => $names,
            'repeats' => \count($names),
            'seconds' => $takes[0]['seconds'] ?? null,
            'reason' => null,
            'agreement' => $agreement,
            'warnings' => [],
            'flag' => null,
            'note' => '',
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encode(array $data): string
    {
        return json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decode(string $file): ?array
    {
        $data = json_decode((string) @file_get_contents($file), true);

        return \is_array($data) ? $data : null;
    }

    /**
     * Writes a new file, or with $replace one that may exist. A write that fails leaves the former file whole.
     */
    private static function write(string $file, string $content, bool $replace = false): void
    {
        if (!$replace && file_exists($file)) {
            throw new \RuntimeException(\sprintf('%s exists already.', $file));
        }
        $temporary = $file.'.tmp';
        if (\strlen($content) !== @file_put_contents($temporary, $content) || !@rename($temporary, $file)) {
            throw new \RuntimeException(\sprintf('Cannot write %s.', $file));
        }
    }
}
