<?php

namespace App\Countdown;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * The console options that override the countdown settings of the editor for one call, shared by sdwa5-dsp:tune,
 * sdwa5-dsp:measure and sdwa5-dsp:countdown. An option left out keeps the stored setting.
 */
final class CountdownOptions
{
    /** option => setting */
    public const MAP = [
        'lead' => 'lead',
        'chime' => 'via',
        'chime-outputs' => 'outputs',
        'chime-trim' => 'trim',
        'speech' => 'speech',
        'end-chime' => 'end',
        'overlay' => 'visual',
    ];

    public static function configure(Command $command): void
    {
        $command
            ->addOption('lead', null, InputOption::VALUE_REQUIRED, 'Countdown: seconds of chimes before the take, 0 for none (default: the editor\'s countdown setting)')
            ->addOption('chime', null, InputOption::VALUE_REQUIRED, 'Countdown: pa (the 8x8 sine test tone on the PA), board (the chime file on the board\'s own output) or none (the overlay only)')
            ->addOption('chime-outputs', null, InputOption::VALUE_REQUIRED, 'Countdown: 8x8 outputs of the PA chime such as out1,out2, all for every routed and unmuted output')
            ->addOption('chime-trim', null, InputOption::VALUE_REQUIRED, 'Countdown: dB added to the gain of each PA output for the loud chime, -60 to 0')
            ->addOption('speech', null, InputOption::VALUE_NEGATABLE, 'Countdown: speak the seconds left with espeak-ng or spd-say on the board\'s own output')
            ->addOption('end-chime', null, InputOption::VALUE_NEGATABLE, 'Countdown: two chimes after the take')
            ->addOption('overlay', null, InputOption::VALUE_NEGATABLE, 'Countdown: show the countdown and the take on every open editor page');
    }

    /**
     * The settings the options name, for CountdownSettings::with().
     *
     * @return array<string, mixed>
     */
    public static function overrides(InputInterface $input): array
    {
        $overrides = [];
        foreach (self::MAP as $option => $setting) {
            $value = $input->getOption($option);
            if (null !== $value) {
                $overrides[$setting] = $value;
            }
        }

        return $overrides;
    }
}
