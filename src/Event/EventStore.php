<?php

namespace App\Event;

use App\AppVersion;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The open event: its directory files/measurements/<date>-<name>/ with the log context.md and the mic places
 * spots.json. The log is only ever appended to, since it holds the notes of the evening.
 */
final readonly class EventStore
{
    private const LOG = '## Log';
    private const TABLE = "| Time | Step | Note |\n|---|---|---|\n";

    public function __construct(
        #[Autowire('%sdwa5_dsp.measurements_dir%')]
        private string $directory,
        #[Autowire('%sdwa5_dsp.event_file%')]
        private string $file,
        private AppVersion $version,
    ) {
    }

    /**
     * @return list<string> directory names, newest first
     */
    public function sessions(): array
    {
        $names = array_values(array_filter(
            array_map(basename(...), glob($this->directory.'/*', \GLOB_ONLYDIR) ?: []),
            self::isSlug(...),
        ));
        rsort($names);

        return $names;
    }

    public function current(): ?string
    {
        $data = is_file($this->file) ? json_decode((string) file_get_contents($this->file), true) : null;
        $slug = \is_array($data) ? ($data['event'] ?? null) : null;

        return \is_string($slug) && self::isSlug($slug) && is_dir($this->directory.'/'.$slug) ? $slug : null;
    }

    /**
     * The directory of a session, of the open event by default.
     */
    public function directory(?string $slug = null): string
    {
        $slug ??= $this->current() ?? throw new \RuntimeException('Open an event first.', 409);
        if (!\in_array($slug, $this->sessions(), true)) {
            throw new \InvalidArgumentException(\sprintf('There is no session "%s".', $slug));
        }

        return $this->directory.'/'.$slug;
    }

    /**
     * Opens a session, a new one or one that exists. Its context.md is written once and never replaced.
     */
    public function open(string $slug): void
    {
        if (!self::isSlug($slug)) {
            throw new \InvalidArgumentException('An event is named by its day and a short name in lower case, such as 2026-12-19-krampustek.');
        }
        $directory = $this->directory.'/'.$slug;
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException(\sprintf('Cannot create %s.', $directory));
        }
        $context = $directory.'/context.md';
        if (!file_exists($context)) {
            self::write($context, \sprintf("# %s: context\n\n## Host and versions\n\n- sdwa5-dsp %s\n\n## Rig\n\n%s\n\n%s", $slug, $this->version->current(), self::LOG, self::TABLE));
        }
        self::write($this->file, (string) json_encode(['event' => $slug]));
    }

    /**
     * Appends a row to the log of the open event. The time comes from the browser, since the board's clock may be wrong
     * at a venue.
     */
    public function log(string $time, string $step, string $note): void
    {
        self::checkTime($time);
        if ('' === trim($step.$note)) {
            throw new \InvalidArgumentException('Enter a note.');
        }
        $file = $this->directory().'/context.md';
        $text = is_file($file) ? (string) file_get_contents($file) : '';
        $before = '' === $text || str_ends_with($text, "\n") ? '' : "\n";
        if (null === self::table($text)) {
            // Without a log at its end the file gets one, so that a row never lands in another section
            $before .= ('' === $text ? '' : "\n").self::LOG."\n\n".self::TABLE;
        }
        if (false === @file_put_contents($file, \sprintf("%s| %s | %s | %s |\n", $before, $time, self::cell($step), self::cell($note)), \FILE_APPEND | \LOCK_EX)) {
            throw new \RuntimeException(\sprintf('Cannot write %s.', $file));
        }
    }

    public static function checkTime(string $time): void
    {
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time)) {
            throw new \InvalidArgumentException('"time" must be a time of day such as 18:05.');
        }
    }

    /**
     * Logs what a request did, when an event is open and the request named its time. Returns the error of a log that
     * failed, so that the action it reports still counts.
     */
    public function note(mixed $time, string $step, string $note): ?string
    {
        if (!\is_string($time) || null === $this->current()) {
            return null;
        }
        try {
            $this->log($time, $step, $note);

            return null;
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /**
     * @return list<array{time: string, step: string, note: string}> the last rows of the log, oldest first
     */
    public function rows(int $limit = 30): array
    {
        $file = $this->directory().'/context.md';
        $table = self::table(is_file($file) ? (string) file_get_contents($file) : '');
        $rows = [];
        foreach (explode("\n", $table ?? '') as $line) {
            if (!str_starts_with($line, '|') || str_starts_with($line, '|---') || str_starts_with($line, '| Time |')) {
                continue;
            }
            $cells = preg_split('/(?<!\\\\)\|/', trim($line, "| \t\r")) ?: [];
            $cells = array_map(static fn (string $cell): string => str_replace('\|', '|', trim($cell)), array_pad($cells, 3, ''));
            $rows[] = ['time' => $cells[0], 'step' => $cells[1], 'note' => implode(' | ', \array_slice($cells, 2))];
        }

        return \array_slice($rows, -$limit);
    }

    /**
     * Where the mics stand: {"temperature_c": 20.0, "inputs": {"1": {"mic", "spot", "distance_cm", "height_cm"}}}.
     *
     * @return array{temperature_c: float, inputs: array<int, array{mic: string, spot: string, distance_cm: float|null, height_cm: float|null}>}
     */
    public function spots(?string $slug = null): array
    {
        $file = $this->directory($slug).'/spots.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return self::checkedSpots(\is_array($data) ? $data : ['temperature_c' => 20.0, 'inputs' => []]);
    }

    /**
     * @param array<mixed> $spots as spots() returns them; the file before is kept beside the new one
     */
    public function saveSpots(array $spots): void
    {
        $spots = self::checkedSpots($spots);
        $file = $this->directory().'/spots.json';
        if (file_exists($file)) {
            $base = \sprintf('%s/spots-%s', \dirname($file), date('Ymd-His'));
            $kept = $base.'.json';
            for ($n = 2; file_exists($kept); ++$n) {
                $kept = \sprintf('%s-%d.json', $base, $n);
            }
            if (!@rename($file, $kept)) {
                throw new \RuntimeException(\sprintf('Cannot keep the former %s.', $file));
            }
        }
        self::write($file, json_encode($spots, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR | \JSON_FORCE_OBJECT | \JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param array<mixed> $spots
     *
     * @return array{temperature_c: float, inputs: array<int, array{mic: string, spot: string, distance_cm: float|null, height_cm: float|null}>}
     */
    private static function checkedSpots(array $spots): array
    {
        $inputs = [];
        foreach (\is_array($spots['inputs'] ?? null) ? $spots['inputs'] : throw new \InvalidArgumentException('"inputs" must be an object.') as $input => $spot) {
            if (!\is_int($input) || $input < 1 || $input > 32 || !\is_array($spot)) {
                throw new \InvalidArgumentException('"inputs" maps inputs 1 to 32 to their mic.');
            }
            $inputs[$input] = [
                'mic' => self::text($spot, 'mic'),
                'spot' => self::text($spot, 'spot'),
                'distance_cm' => self::number($spot, 'distance_cm', 10, 10000),
                'height_cm' => self::number($spot, 'height_cm', 0, 1000),
            ];
        }
        ksort($inputs);

        return [
            'temperature_c' => self::number($spots, 'temperature_c', -20, 50) ?? throw new \InvalidArgumentException('Enter the temperature.'),
            'inputs' => $inputs,
        ];
    }

    /**
     * @param array<mixed> $values
     */
    private static function number(array $values, string $key, float $min, float $max): ?float
    {
        $value = $values[$key] ?? null;
        if (null === $value) {
            return null;
        }
        if ((!\is_int($value) && !\is_float($value)) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException(\sprintf('"%s" must be a number from %s to %s.', $key, $min, $max));
        }

        return (float) $value;
    }

    /**
     * @param array<mixed> $values
     */
    private static function text(array $values, string $key): string
    {
        $value = $values[$key] ?? '';
        if (!\is_string($value) || mb_strlen($value) > 60) {
            throw new \InvalidArgumentException(\sprintf('"%s" must be a text of at most 60 characters.', $key));
        }

        return trim($value);
    }

    /**
     * What follows the log heading, null unless the log is the last section.
     */
    private static function table(string $text): ?string
    {
        $last = strrpos("\n".$text, "\n## ");
        $section = false === $last ? '' : substr($text, $last);

        return str_starts_with($section, self::LOG."\n") ? substr($section, \strlen(self::LOG)) : null;
    }

    private static function cell(string $text): string
    {
        return str_replace('|', '\|', trim((string) preg_replace('/\s*\R\s*/u', ' ', $text)));
    }

    private static function isSlug(string $name): bool
    {
        return 1 === preg_match('/^\d{4}-\d{2}-\d{2}-[a-z0-9][a-z0-9-]*$/D', $name);
    }

    private static function write(string $file, string $content): void
    {
        $temporary = $file.'.tmp';
        if (false === @file_put_contents($temporary, $content) || !@rename($temporary, $file)) {
            throw new \RuntimeException(\sprintf('Cannot write %s.', $file));
        }
    }
}
