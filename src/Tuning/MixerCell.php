<?php

namespace App\Tuning;

use Symfony\Component\Process\Process;

/**
 * A speaker × mic cell of the home rig's laptop codec (card PCH, ALC256): which speakers play and which mic
 * records, as amixer calls. "bose" plays the headphone jack only, "notebook" the built-in speakers only, "all"
 * both; "internal" records the built-in mic, "headset" the mic of the combo jack.
 */
final class MixerCell
{
    public const CARD = 'PCH';
    public const SPEAKERS = ['bose', 'notebook', 'all'];
    public const MICS = ['internal', 'headset'];

    /**
     * The amixer argument lists of a cell, in order.
     *
     * @return list<list<string>>
     */
    public static function commands(string $speakers, string $mic): array
    {
        if (!\in_array($speakers, self::SPEAKERS, true) || !\in_array($mic, self::MICS, true)) {
            throw new \InvalidArgumentException(\sprintf('A mixer cell is <%s>:<%s>, got "%s:%s".', implode('|', self::SPEAKERS), implode('|', self::MICS), $speakers, $mic));
        }
        $card = ['-q', '-c', self::CARD];
        $commands = [[...$card, 'sset', 'Master', '87', 'unmute']];
        $commands[] = 'notebook' === $speakers ? [...$card, 'sset', 'Headphone', 'mute'] : [...$card, 'sset', 'Headphone', '0dB', 'unmute'];
        $commands[] = 'bose' === $speakers ? [...$card, 'sset', 'Speaker', 'mute'] : [...$card, 'sset', 'Speaker', '87', 'unmute'];
        if ('internal' === $mic) {
            $commands[] = [...$card, 'cset', 'numid=6', '0'];
            $commands[] = [...$card, 'sset', 'Internal Mic Boost', '0'];
            $commands[] = [...$card, 'sset', 'Capture', '63', 'cap'];
        } else {
            $commands[] = [...$card, 'cset', 'numid=6', '2'];
            $commands[] = [...$card, 'sset', 'Front Mic Boost', '3'];
            $commands[] = [...$card, 'sset', 'Capture', '0dB', 'cap'];
        }

        return $commands;
    }

    /**
     * Sets a cell. $amixer runs amixer with the arguments; by default a process that throws on failure.
     *
     * @param (\Closure(list<string>): void)|null $amixer
     */
    public static function apply(string $speakers, string $mic, ?\Closure $amixer = null): void
    {
        $amixer ??= static function (array $arguments): void {
            $process = new Process(['amixer', ...$arguments]);
            $process->setTimeout(10);
            $process->run();
            if (!$process->isSuccessful()) {
                throw new \RuntimeException(\sprintf('amixer %s failed: %s', implode(' ', $arguments), trim($process->getErrorOutput())));
            }
        };
        foreach (self::commands($speakers, $mic) as $arguments) {
            $amixer($arguments);
        }
    }
}
