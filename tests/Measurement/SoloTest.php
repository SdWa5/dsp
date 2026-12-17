<?php

namespace App\Tests\Measurement;

use App\Measurement\Fade;
use App\Measurement\Solo;
use App\Protocol\Channel;
use App\Protocol\Commands;
use App\Protocol\Frame;
use App\Protocol\Opcode;
use App\Protocol\Scale;
use App\Transport\DemoTransport;
use PHPUnit\Framework\TestCase;

/**
 * Solo plans on the demo state: Out1+Out2 and Out5+Out6 linked, Out8 muted, the test tone on white noise.
 */
final class SoloTest extends TestCase
{
    private const DEMO = __DIR__.'/../../resources/demo_config.bin';

    /**
     * @return array<mixed>
     */
    private static function demo(): array
    {
        return DemoTransport::fromFile(self::DEMO)->state()->toDevice()->toArray();
    }

    /**
     * @param list<Frame> $frames
     *
     * @return list<string>
     */
    private static function hex(array $frames): array
    {
        return array_map(static fn (Frame $frame): string => $frame->shortHex(), $frames);
    }

    /**
     * @param list<Frame> $frames
     *
     * @return list<string>
     */
    private static function expected(array $frames): array
    {
        return self::hex($frames);
    }

    public function testAnOutputPlaysWithItsLinkGroupAndTheReference(): void
    {
        $solo = Solo::plan(self::demo(), [Channel::output(2)], -20.0, Channel::output(8));

        self::assertSame([8, 9, 15], $solo->played);
        self::assertTrue($solo->solo);
        self::assertSame(15, $solo->reference);
        self::assertSame([8 => ['from' => 0.0, 'to' => -20.0], 9 => ['from' => 0.0, 'to' => -20.0]], $solo->gains);
        self::assertSame(self::expected([
            Commands::mute(10, true), Commands::mute(11, true), Commands::mute(12, true), Commands::mute(13, true), Commands::mute(14, true),
            Commands::gain(8, Scale::dbToGain(-20.0)), Commands::gain(9, Scale::dbToGain(-20.0)),
            Commands::mute(15, false),
        ]), self::hex($solo->setup));
        self::assertSame(self::expected([
            Commands::mute(15, true),
            Commands::gain(8, 280), Commands::gain(9, 280),
            Commands::mute(10, false), Commands::mute(11, false), Commands::mute(12, false), Commands::mute(13, false), Commands::mute(14, false),
        ]), self::hex($solo->restore));
        self::assertSame(['Out1, Out2 are linked and play together.', 'Out8 was muted and plays for the recording.'], $solo->notes);
        self::assertSame([
            // In the demo, In1 and In2 are muted and In5 to In8 at gain raw 0
            'Out8 takes In1, In2, which are all muted or at gain raw 0, so it plays nothing. The test tone enters the inputs before their gain and mute.',
            'Out1 has its compressor on (Limit from 0.0 dB), which can hold the level down.',
            'Out2 has its compressor on (Limit from 0.0 dB), which can hold the level down.',
            'The test tone was already on (White Noise). It goes back on after the recording.',
            'The reference output Out8 is not flat (-6.0 dB at compressor 1:1.0), so its loopback carries these settings.',
        ], $solo->warnings);
    }

    public function testATrimRunsACompressorAt1To1AtExactGain(): void
    {
        // Out7 at 0 dB with the factory compressor 1:1.0 from +20 dB, attack 50 ms, release 200 ms
        $solo = Solo::plan(self::demo(), [Channel::output(7)], -20.0, Channel::output(8));

        self::assertSame(self::expected([
            Commands::mute(8, true), Commands::mute(9, true), Commands::mute(10, true), Commands::mute(11, true), Commands::mute(12, true), Commands::mute(13, true),
            Commands::compressor(14, 1, 0, 49, 199, 220),
            Commands::gain(14, Scale::dbToGain(-20.0)),
            Commands::mute(15, false),
        ]), self::hex($solo->setup));
        self::assertSame(self::expected([
            Commands::mute(15, true),
            Commands::gain(14, 280),
            Commands::compressor(14, 0, 0, 49, 199, 220),
            Commands::mute(8, false), Commands::mute(9, false), Commands::mute(10, false), Commands::mute(11, false), Commands::mute(12, false), Commands::mute(13, false),
        ]), self::hex($solo->restore));
        self::assertContains('The recording runs the compressor of Out7 at 1:1.1 from +20 dB. At 1:1.0 the 8x8 exaggerates a trim and adds the spectrum mirrored at 24 kHz.', $solo->notes);

        // Without a trim the output plays as set, and a gain off 0 dB at 1:1.0 is reported
        $solo = Solo::plan(self::demo(), [Channel::output(3), Channel::output(7)]);
        self::assertSame([], array_filter($solo->setup, static fn (Frame $frame): bool => Opcode::Compressor === $frame->opcode()), 'No compressor write');
        self::assertContains('Out3 is set to +5.0 dB with its compressor at 1:1.0, where the 8x8 exaggerates every gain but 0 dB and adds the spectrum mirrored at 24 kHz.', $solo->warnings);
        self::assertCount(1, array_filter($solo->warnings, static fn (string $warning): bool => str_contains($warning, 'exaggerates')), 'Out7 at 0 dB is exact');
    }

    public function testWithoutOutputsEveryOutputPlaysAsSet(): void
    {
        $solo = Solo::plan(self::demo(), null, 0.0, Channel::output(8));

        self::assertSame([8, 9, 10, 11, 12, 13, 14, 15], $solo->played);
        self::assertFalse($solo->solo);
        self::assertSame([], $solo->gains);
        self::assertSame(self::expected([Commands::mute(15, false)]), self::hex($solo->setup));
        self::assertSame(self::expected([Commands::mute(15, true)]), self::hex($solo->restore));

        $solo = Solo::plan(self::demo(), null);
        self::assertSame([8, 9, 10, 11, 12, 13, 14], $solo->played, 'Out8 stays muted without a reference');
        self::assertSame([], $solo->setup);
    }

    public function testTheTrimStartsFromEachGainAndStopsAtTheLimits(): void
    {
        // Out4 at +10 dB reaches +12 only, Out5 and Out6 go from -6 to -1 dB
        $solo = Solo::plan(self::demo(), [Channel::output(4), Channel::output(5)], 5.0);

        self::assertSame([11, 12, 13], $solo->played);
        self::assertSame([11 => ['from' => 10.0, 'to' => 12.0], 12 => ['from' => -6.0, 'to' => -1.0], 13 => ['from' => -6.0, 'to' => -1.0]], $solo->gains);
        self::assertContains(Commands::gain(11, Scale::GAIN_MAX)->shortHex(), self::hex($solo->setup));

        $solo = Solo::plan(self::demo(), [Channel::output(7)], -70.0);
        self::assertSame([14 => ['from' => 0.0, 'to' => -60.0]], $solo->gains);
    }

    public function testTheFadeStepsTheAskedOutputsButNotTheReference(): void
    {
        // Out3 alone at -20 dB against the reference Out7: ten steps of 0.05 s from -60 dB to the trimmed gain
        $out3 = Channel::output(3);
        $solo = Solo::plan(self::demo(), [$out3], -20.0, Channel::output(7));
        $fade = $solo->fade(0.5);

        self::assertNotNull($fade);
        self::assertSame([$out3], array_keys($solo->levels));
        self::assertEqualsWithDelta(0.05, $fade->step, 1e-9);
        self::assertCount(10, $fade->up);
        self::assertCount(10, $fade->down);

        $floor = Scale::dbToGain(Fade::FLOOR_DB);
        $from = Scale::gainToDb($floor);
        $to = Scale::gainToDb($solo->levels[$out3]['during']);
        self::assertSame(self::hex([Commands::gain($out3, $floor)]), self::hex($fade->floor));
        self::assertSame(self::hex([Commands::gain($out3, Scale::dbToGain($from + ($to - $from) * 0.1))]), self::hex($fade->up[0]));
        self::assertSame(self::hex([Commands::gain($out3, Scale::dbToGain($from + ($to - $from) * 0.5))]), self::hex($fade->up[4]));
        self::assertSame(self::hex([Commands::gain($out3, $solo->levels[$out3]['during'])]), self::hex($fade->up[9]));
        self::assertSame(self::hex([Commands::gain($out3, Scale::dbToGain($from + ($to - $from) * 0.9))]), self::hex($fade->down[0]));
        self::assertSame(self::hex($fade->floor), self::hex($fade->down[9]));
        self::assertSame(self::hex([Commands::gain($out3, $solo->levels[$out3]['raw'])]), self::hex($fade->back));
        self::assertSame(Scale::dbToGain($solo->gains[$out3]['to']), $solo->levels[$out3]['during']);

        self::assertNull($solo->fade(0.0));
    }

    public function testWithoutATrimTheFadeEndsAtTheGainAsSet(): void
    {
        $out4 = Channel::output(4);
        $solo = Solo::plan(self::demo(), [$out4]);
        $fade = $solo->fade(0.1);

        self::assertNotNull($fade);
        self::assertCount(2, $fade->up);
        self::assertSame($solo->levels[$out4]['raw'], $solo->levels[$out4]['during']);
        self::assertSame(self::hex([Commands::gain($out4, $solo->levels[$out4]['raw'])]), self::hex($fade->up[1]));
    }

    public function testSetupThenRestoreEndsInTheSnapshot(): void
    {
        $before = self::demo();
        $solo = Solo::plan($before, [Channel::output(3), Channel::output(6)], -20.0, Channel::output(8));
        $device = DemoTransport::fromFile(self::DEMO)->state();

        foreach ($solo->setup as $frame) {
            $device->apply($frame);
        }
        $during = $device->toDevice()->toArray();
        foreach ($solo->restore as $frame) {
            $device->apply($frame);
        }

        self::assertIsArray($during['outputs']);
        self::assertSame([true, true, false, true, false, false, true, false], array_column($during['outputs'], 'mute'));
        self::assertSame([15, 15, 1, 0, 1, 1, 0, 0], array_column(array_column($during['outputs'], 'comp'), 'ratio'), 'Out3, Out5 and Out6 trim at 1:1.1');
        self::assertSame($before, $device->toDevice()->toArray());
    }

    public function testWarnsAboutWhatHoldsTheLevelOrColoursTheReference(): void
    {
        $state = self::demo();
        \assert(\is_array($state['outputs']) && \is_array($state['outputs'][2]) && \is_array($state['outputs'][7]) && \is_array($state['outputs'][7]['peq']) && \is_array($state['outputs'][7]['peq'][1]));
        \assert(\is_array($state['groups']) && \is_array($state['sub']) && \is_array($state['aux']));
        $state['outputs'][2]['route'] = 0;
        $state['groups'][4] = ['gain' => 80, 'mute' => false, 'mask' => 0b100];
        $state['sub'][1] = ['gain' => 100, 'mute' => true, 'mask' => 0b1000000];
        $state['aux']['select'] = 3;
        $state['outputs'][7]['delay'] = 48;
        $state['outputs'][7]['peq'][1]['gain'] = 130;
        $state['tone_mode'] = 0;

        $solo = Solo::plan($state, [Channel::output(3), Channel::output(7)], 0.0, Channel::output(8));

        self::assertSame([
            'Out3 has no input routed, so it plays nothing.',
            'Out7 takes In1, In2, which are all muted or at gain raw 0, so it plays nothing. The test tone enters the inputs before their gain and mute.',
            'Out8 takes In1, In2, which are all muted or at gain raw 0, so it plays nothing. The test tone enters the inputs before their gain and mute.',
            'Out3 is set to +5.0 dB with its compressor at 1:1.0, where the 8x8 exaggerates every gain but 0 dB and adds the spectrum mirrored at 24 kHz.',
            'Output group 1 holds Out3 at 80 %.',
            'Sub control mutes Out7.',
            'The Aux takes In1+In2 and is not muted. If the test tone enters at the inputs, the Aux plays it too.',
            'The reference output Out8 is not flat (PEQ 2, -6.0 dB at compressor 1:1.0, delay), so its loopback carries these settings.',
        ], $solo->warnings);
    }

    public function testWarnsWhenEveryRoutedInputIsSilent(): void
    {
        $state = self::demo();
        \assert(\is_array($state['outputs']) && \is_array($state['outputs'][6]) && \is_array($state['inputs']) && \is_array($state['inputs'][6]) && \is_array($state['inputs'][7]));
        $state['outputs'][6]['route'] = 0b11000000;
        $state['inputs'][6]['gain'] = 0;
        $state['inputs'][7]['mute'] = true;
        $warning = 'Out7 takes In7, In8, which are all muted or at gain raw 0, so it plays nothing. The test tone enters the inputs before their gain and mute.';

        self::assertContains($warning, Solo::plan($state, [Channel::output(7)])->warnings);

        // The demo has In8 at gain raw 0 as well
        $state['inputs'][7] = ['gain' => 280, 'mute' => false] + $state['inputs'][7];
        self::assertNotContains($warning, Solo::plan($state, [Channel::output(7)])->warnings);

        $state['outputs'][6]['route'] = 0b1000000;
        self::assertContains('Out7 takes In7, which is muted or at gain raw 0, so it plays nothing. The test tone enters the inputs before their gain and mute.', Solo::plan($state, [Channel::output(7)])->warnings);
    }

    public function testRefusesWhatCannotPlayAlone(): void
    {
        $cases = [
            'linked (Out1, Out2)' => static fn () => Solo::plan(self::demo(), [Channel::output(3)], 0.0, Channel::output(1)),
            'Out8 is the reference output' => static fn () => Solo::plan(self::demo(), [Channel::output(8)], 0.0, Channel::output(8)),
            'Only outputs' => static fn () => Solo::plan(self::demo(), [Channel::input(1)]),
            'no outputs' => static fn () => Solo::plan([], null),
        ];
        foreach ($cases as $message => $plan) {
            try {
                $plan();
                self::fail('Accepted: '.$message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }
}
