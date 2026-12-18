<?php

namespace App\Countdown;

use App\Bridge\BridgeClient;
use App\Measurement\Interrupt;
use App\Measurement\MeasurementState;
use App\Measurement\Playback;
use App\Measurement\TestTone;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The stored countdown settings (settings.json in the countdown directory), the shared state of the running countdown
 * (CountdownState) and the player built from them, shared by the editor and the commands.
 */
final class CountdownFactory
{
    public function __construct(
        #[Autowire('%sdwa5_dsp.countdown_dir%')]
        private readonly string $directory,
        private readonly MeasurementState $measuring,
        #[Autowire('%kernel.project_dir%/tools/home-rig/chime.wav')]
        private readonly string $chime,
    ) {
    }

    public function file(): string
    {
        return $this->directory.'/settings.json';
    }

    public function state(): CountdownState
    {
        return new CountdownState($this->directory);
    }

    public function settings(): CountdownSettings
    {
        return CountdownSettings::load($this->file());
    }

    public function save(CountdownSettings $settings): void
    {
        $settings->save($this->file());
    }

    /**
     * Whether the board can speak: espeak-ng or spd-say is installed.
     */
    public function speechAvailable(): bool
    {
        return null !== Speech::engine();
    }

    /**
     * The player of $settings. $interrupt, a fresh one when null, also triggers on the overlay's Cancel; pass the
     * Interrupt of the takes, so a cancel during the take stops it as well.
     *
     * @param (\Closure(string): void)|null $progress
     */
    public function create(BridgeClient $bridge, CountdownSettings $settings, ?Interrupt $interrupt = null, ?\Closure $progress = null): CountdownPlayer
    {
        $state = $this->state();
        $interrupt ??= new Interrupt();
        $interrupt->watch($state->takeCancel(...));
        $playback = new Playback($bridge, interrupt: $interrupt, quiet: Playback::QUIET);
        $chimes = match ($settings->via) {
            'pa' => new PaChimes($bridge, $playback, $settings->channels(), $settings->trim, TestTone::parse('sine:'.$settings->sine), $settings->loud, $settings->quiet, $progress),
            'board' => new BoardChimes($settings->playback, $this->chime, $this->directory, $settings->loud, $settings->quiet),
            default => new SilentChimes(),
        };
        $engine = $settings->speech ? Speech::engine() : null;
        if ($settings->speech && null === $engine && null !== $progress) {
            $progress('Speech is on, but neither espeak-ng nor spd-say is installed, so the countdown only chimes.');
        }

        return new CountdownPlayer(
            $settings,
            $chimes,
            $playback,
            null === $engine ? null : new Speech($engine, $settings->playback),
            fn (): bool => $this->measuring->status()['measuring'],
            $interrupt,
            $progress,
            state: $state,
        );
    }
}
