<?php

namespace App\Tuning;

use App\Measurement\Levels;
use App\Measurement\Polarity;
use App\Measurement\Response;
use App\Protocol\Scale;

/**
 * The tuning decisions of a take with several mics, see TakeSet.
 *
 * Gains, EQ, level and system EQ fit the power average of the mics' magnitudes, which describes the area the mics
 * span rather than one spot. Align, phase and check solve per mic and propose from the first mic, because a delay or
 * an allpass from averaged phases fits no place; the further mics show the spread, and opposite polarities refuse
 * the step. With one mic every helper returns the first mic's own result unchanged. Magnitudes and bands lose each
 * mic's calibration curve (see TakeSet) before they are averaged, as measure does with --cal.
 */
final class Mics
{
    /**
     * The magnitude of shot $k smoothed over $octaves: the first mic's own with one mic, else the power average of
     * every mic's on the first mic's grid; each mic without its calibration curve.
     */
    public static function magnitude(TakeSet $set, int $k, float $octaves): Response
    {
        $first = self::calibrated(ComplexResponse::fromTransfer($set->transfers[$k])->smoothed($octaves), $set->calibrations[0] ?? null);
        if ([] === $set->mics) {
            return $first;
        }
        $responses = [$first];
        foreach ($set->mics as $m => $mic) {
            $smoothed = self::calibrated(ComplexResponse::fromTransfer($mic['transfers'][$k])->smoothed($octaves), $set->calibrations[$m + 1] ?? null);
            $responses[] = $smoothed->freqs === $first->freqs ? $smoothed : $smoothed->resample($first->freqs);
        }

        return Response::average($responses);
    }

    /**
     * The third octaves of shot $k: the first mic's with one mic, else each band's level as the power average of the
     * mics that heard it, with their lowest coherence and the first mic's phase; each mic without its calibration
     * curve. Bands pair by frequency, and a mic that lacks a band or reads the floor there is left out of it; a band
     * no mic heard stays at the floor.
     *
     * @return list<array{hz: float, label: string, db: float, phase: float|null, coherence: float}>
     */
    public static function bands(TakeSet $set, int $k): array
    {
        $bands = self::calibratedBands($set->transfers[$k]->bands, $set->calibrations[0] ?? null);
        if ([] === $set->mics) {
            return $bands;
        }
        $others = [];
        foreach ($set->mics as $m => $mic) {
            foreach (self::calibratedBands($mic['transfers'][$k]->bands, $set->calibrations[$m + 1] ?? null) as $other) {
                $others[$m][self::bandKey($other['hz'])] = $other;
            }
        }
        foreach ($bands as $i => $band) {
            $heard = array_filter(
                [$band, ...array_filter(array_map(static fn (array $micBands): ?array => $micBands[self::bandKey($band['hz'])] ?? null, $others))],
                static fn (array $b): bool => $b['db'] > Levels::FLOOR,
            );
            if ([] === $heard) {
                continue;
            }
            $bands[$i]['db'] = 10 * log10(array_sum(array_map(static fn (array $b): float => 10 ** ($b['db'] / 10), $heard)) / \count($heard));
            $bands[$i]['coherence'] = min(array_column($heard, 'coherence'));
        }

        return $bands;
    }

    /**
     * A band's centre as a key, to the 0.1 Hz a take's JSON keeps.
     */
    private static function bandKey(float $hz): string
    {
        return \sprintf('%.1f', $hz);
    }

    private static function calibrated(Response $response, ?Response $calibration): Response
    {
        return null === $calibration ? $response : $response->minus($calibration);
    }

    /**
     * The bands without the calibration curve at their centres; silent bands stay silent.
     *
     * @param list<array{hz: float, label: string, db: float, phase: float|null, coherence: float}> $bands
     *
     * @return list<array{hz: float, label: string, db: float, phase: float|null, coherence: float}>
     */
    private static function calibratedBands(array $bands, ?Response $calibration): array
    {
        if (null === $calibration) {
            return $bands;
        }

        return array_map(static fn (array $band): array => ['db' => $band['db'] <= Levels::FLOOR ? $band['db'] : $band['db'] - $calibration->at($band['hz'])] + $band, $bands);
    }

    /**
     * Refuses when one mic hears $subject normal and another inverted; an unclear polarity disagrees with none.
     *
     * @param array<string, Polarity|bool> $polarities mic label => polarity, or whether the step inverts
     */
    public static function agree(string $subject, array $polarities): void
    {
        $values = array_map(static fn (Polarity|bool $p): ?bool => match (true) {
            \is_bool($p) => $p,
            Polarity::Inverted === $p => true,
            Polarity::Normal === $p => false,
            default => null,
        }, $polarities);
        if (\count(array_unique(array_filter($values, 'is_bool'))) > 1) {
            throw new \RuntimeException(\sprintf('The mics disagree on the polarity of %s (%s), so no proposal fits them all. Move the mics closer together or onto one axis and repeat.', $subject, implode(', ', array_map(static fn (string $label, Polarity|bool $p): string => $label.' '.(\is_bool($p) ? ($p ? 'inverted' : 'not inverted') : $p->value), array_keys($polarities), $polarities))));
        }
    }

    /**
     * Whether shot 1 sums with shot 0 inverted, per mic label, for every mic with a clear arrival of both: the
     * input of agree() for a step that takes two groups but solves no align itself. $from and $to give the region,
     * see Align::region().
     *
     * @return array<string, bool>
     */
    public static function inverts(TakeSet $set, ?float $from = null, ?float $to = null): array
    {
        $inverts = [];
        for ($m = 0; $m < $set->micCount(); ++$m) {
            $mic = $set->forMic($m);
            try {
                $solution = Align::solveTransfers($mic->transfers[0], $mic->transfers[1], $from, $to);
            } catch (\RuntimeException) {
                $solution = null;
            }
            if (null !== $solution) {
                $inverts[$set->micLabel($m)] = $solution['invert'];
            }
        }

        return $inverts;
    }

    /**
     * The per-mic part of an align proposal from the solutions of the proposed run, mic label => solution or why there
     * is none: the proposal keys, the summary's sentence and a warning per mic without a solution.
     *
     * @param array<string, array{delay: float, invert: bool}|string> $solutions
     *
     * @return array{array{mics: list<array{mic: string, delay: float|null, invert: bool|null}>, mic_spread: float|null}, string, list<string>}
     */
    public static function alignReport(array $solutions): array
    {
        $warnings = [];
        foreach ($solutions as $label => $solution) {
            if (\is_string($solution)) {
                $warnings[] = \sprintf('The mic on %s gives no solution, so it is left out of the spread: %s', $label, $solution);
            }
        }
        $spread = self::spread(array_values(array_map(static fn (array $s): float => $s['delay'], array_filter($solutions, 'is_array'))));
        $labels = array_map(strval(...), array_keys($solutions));

        return [
            [
                'mics' => array_map(static fn (string $label, array|string $s): array => \is_string($s)
                    ? ['mic' => $label, 'delay' => null, 'invert' => null]
                    : ['mic' => $label, 'delay' => round($s['delay'], 2), 'invert' => $s['invert']], $labels, array_values($solutions)),
                'mic_spread' => null === $spread ? null : round($spread, 2),
            ],
            \sprintf(
                ' Per mic %s%s.',
                implode(', ', array_map(static fn (string $label, array|string $s): string => \is_string($s) ? $label.' no solution' : \sprintf('%s %+.2f', $label, $s['delay']), $labels, array_values($solutions))),
                null === $spread ? '' : \sprintf(' samples, spread %.2f samples', $spread),
            ),
            $warnings,
        ];
    }

    /**
     * The phase step on every further mic of the take, with $first the first mic's match: the proposal keys (every
     * mic's allpass and the spread of their centre frequencies in Hz), the summary's sentence and a warning per mic
     * without a solution. $from and $to give the region, see Align::region().
     *
     * @param array{side: 'a'|'b'|null, freq: int, lossBefore: float, lossAfter: float} $first
     * @param array<string, mixed>                                                      $state
     * @param non-empty-list<int>                                                       $a
     * @param non-empty-list<int>                                                       $b
     *
     * @return array{array{mics: list<array{mic: string, side: 'a'|'b'|null, hz: float|null, loss_before: float|null, loss_after: float|null}>, mic_spread: float|null}, string, list<string>}
     */
    public static function phase(TakeSet $set, array $first, array $state, array $a, array $b, int $band, string $groupA, string $groupB, ?float $from = null, ?float $to = null): array
    {
        $matches = [$set->micLabel(0) => $first];
        $warnings = [];
        foreach ($set->mics as $m => $mic) {
            try {
                $matches[$set->micLabel($m + 1)] = PhaseMatch::propose(ComplexResponse::fromTransfer($mic['transfers'][0]), ComplexResponse::fromTransfer($mic['transfers'][1]), $state, $a, $b, $band, from: $from, to: $to);
            } catch (\RuntimeException $e) {
                $matches[$set->micLabel($m + 1)] = $e->getMessage();
                $warnings[] = \sprintf('The mic on %s gives no solution, so it is left out of the spread: %s', $set->micLabel($m + 1), $e->getMessage());
            }
        }
        $hz = static fn (array|string $p): ?float => \is_string($p) || null === $p['side'] ? null : Scale::indexToHz($p['freq']);
        $spread = self::spread(array_values(array_map($hz, $matches)));
        $labels = array_map(strval(...), array_keys($matches));

        return [
            [
                'mics' => array_map(static fn (string $label, array|string $p): array => \is_string($p)
                    ? ['mic' => $label, 'side' => null, 'hz' => null, 'loss_before' => null, 'loss_after' => null]
                    : ['mic' => $label, 'side' => $p['side'], 'hz' => null === ($f = $hz($p)) ? null : round($f, 1), 'loss_before' => round($p['lossBefore'], 2), 'loss_after' => round($p['lossAfter'], 2)], $labels, array_values($matches)),
                'mic_spread' => null === $spread ? null : round($spread, 1),
            ],
            \sprintf(
                ' Per mic %s%s.',
                implode(', ', array_map(static fn (string $label, array|string $p): string => match (true) {
                    \is_string($p) => $label.' no solution',
                    null === $p['side'] => $label.' none',
                    default => \sprintf('%s on %s at %s', $label, 'a' === $p['side'] ? $groupA : $groupB, Scale::formatHz(Scale::indexToHz($p['freq']))),
                }, $labels, array_values($matches))),
                null === $spread ? '' : \sprintf(', spread %.0f Hz', $spread),
            ),
            $warnings,
        ];
    }

    /**
     * The spread of per-mic values, the largest minus the smallest; null with fewer than two values.
     *
     * @param list<float|null> $values
     */
    public static function spread(array $values): ?float
    {
        $values = array_values(array_filter($values, 'is_float'));

        return \count($values) < 2 ? null : max($values) - min($values);
    }
}
