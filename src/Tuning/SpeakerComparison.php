<?php

namespace App\Tuning;

/**
 * Ranks speakers of one model by how far each lies from the model, as measured by every mic.
 *
 * The reference per condition (a mic, or a mic with one reference signal) is the mean of all speakers in it, so
 * a mic's own colouring is in every speaker and its reference alike and cancels out. A speaker's score is the RMS
 * over frequency of its deviation, averaged over conditions first; a model spec as reference is a later step.
 */
final class SpeakerComparison
{
    /** Fewest speakers and conditions for a ranking; one of either leaves nothing to compare against */
    public const MIN_SPEAKERS = 2;
    public const MIN_CONDITIONS = 2;

    /**
     * @param array<string, array<string, list<array{float, float}>>> $curves condition => speaker => points as
     *                                                                        [x, dB] on one x grid; every
     *                                                                        condition holds every speaker
     *
     * @return array<string, float>|null RMS deviation in dB by speaker, truest first; null with too few
     *                                   speakers or conditions
     *
     * @throws \InvalidArgumentException when a condition lacks a speaker another one has
     */
    public static function rank(array $curves): ?array
    {
        $speakers = array_keys(reset($curves) ?: []);
        if (\count($curves) < self::MIN_CONDITIONS || \count($speakers) < self::MIN_SPEAKERS) {
            return null;
        }
        $deviations = [];
        foreach ($curves as $condition => $bySpeaker) {
            if (array_keys($bySpeaker) != $speakers) {
                throw new \InvalidArgumentException(\sprintf('Condition %s does not hold the speakers %s.', $condition, implode(', ', $speakers)));
            }
            $reference = Statistics::deviation(array_values($bySpeaker));
            foreach ($bySpeaker as $speaker => $points) {
                foreach ($points as $i => [, $db]) {
                    $deviations[$speaker][$i][] = $db - $reference[$i][3];
                }
            }
        }
        $scores = [];
        foreach ($deviations as $speaker => $perPoint) {
            $squares = array_map(static fn (array $d): float => (array_sum($d) / \count($d)) ** 2, $perPoint);
            $scores[(string) $speaker] = sqrt(array_sum($squares) / max(1, \count($squares)));
        }
        asort($scores);

        return $scores;
    }
}
