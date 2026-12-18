<?php

declare(strict_types=1);

namespace App\Stack;

/**
 * The review of a preset pair: per parameter its value, who or what set it, the measurement it rests on, and how
 * certain it is, from <date>-<label>.review.json beside the pair's 8x8 dump.
 */
final class StackReview
{
    public const CERTAINTIES = ['high', 'medium', 'low'];

    /**
     * @param list<array{parameter: string, value: string, set_by: string, basis: string, certainty: string, note: string}> $rows
     */
    public function __construct(public readonly string $reviewed, public readonly string $about, public readonly array $rows)
    {
    }

    /**
     * The review file of a dump: its path with .bin replaced by .review.json.
     */
    public static function path(string $dump): string
    {
        return (preg_replace('/\.bin$/', '', $dump) ?? $dump).'.review.json';
    }

    /**
     * The review beside a dump, null when there is none.
     *
     * @throws \UnexpectedValueException when the file is not a valid review
     * @throws \JsonException            when it is not JSON
     */
    public static function find(string $dump): ?self
    {
        $path = self::path($dump);
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        if (!\is_array($data) || !\is_string($data['reviewed'] ?? null) || !\is_string($data['about'] ?? null) || !\is_array($data['rows'] ?? null)) {
            throw new \UnexpectedValueException(\sprintf('Invalid review %s: it needs reviewed, about and rows.', $path));
        }
        $rows = [];
        foreach (array_values($data['rows']) as $index => $row) {
            if (!\is_array($row)) {
                throw new \UnexpectedValueException(\sprintf('Invalid review %s: row %d is no object.', $path, $index + 1));
            }
            $text = static function (string $key) use ($row, $path, $index): string {
                $value = $row[$key] ?? null;
                if (!\is_string($value)) {
                    throw new \UnexpectedValueException(\sprintf('Invalid review %s: row %d has no text %s.', $path, $index + 1, $key));
                }

                return $value;
            };
            $clean = ['parameter' => $text('parameter'), 'value' => $text('value'), 'set_by' => $text('set_by'), 'basis' => $text('basis'), 'certainty' => $text('certainty'), 'note' => $text('note')];
            if (!\in_array($clean['certainty'], self::CERTAINTIES, true)) {
                throw new \UnexpectedValueException(\sprintf('Invalid review %s: row %d has certainty "%s", not one of %s.', $path, $index + 1, $clean['certainty'], implode(', ', self::CERTAINTIES)));
            }
            $rows[] = $clean;
        }

        return new self($data['reviewed'], $data['about'], $rows);
    }
}
