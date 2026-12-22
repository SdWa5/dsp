<?php

namespace App\Tests\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Bridge\HistoryPatch;
use App\Measurement\Levels;
use App\Measurement\Playback;
use App\Measurement\RecorderFactory;
use App\Measurement\Response;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeDuplex;
use App\Tests\Support\TuningBase;
use App\Tuning\RigFactory;
use App\Tuning\Settle;
use App\Tuning\Tuning;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The tuning session on the simulated device with FakeDuplex as the room, both boxes 140 samples from the mic:
 * Out1 low pass and Out2 high pass, Linkwitz-Riley 24 dB at 1 kHz, Out2 planted inverted and 12 samples late.
 */
final class TuningTest extends TestCase
{
    private BridgeProcess $bridge;
    private BridgeClient $client;
    private string $directory;
    private Tuning $tuning;

    protected function setUp(): void
    {
        FakeDuplex::reset();
        FakeDuplex::$delays = [1 => 140.0, 2 => 140.0];
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-tuning-'.bin2hex(random_bytes(4));
        $this->bridge = new BridgeProcess();
        $this->client = new BridgeClient($this->bridge->socket);
        TuningBase::apply($this->client);
        $this->set([
            'outputs.0.lpf.freq' => 170, 'outputs.0.lpf.slope' => 10,
            'outputs.1.hpf.freq' => 170, 'outputs.1.hpf.slope' => 10,
        ]);
        $this->tuning = new Tuning($this->client, $this->directory, new RigFactory(new FakeDuplex(new RecorderFactory())));
    }

    protected function tearDown(): void
    {
        FakeDuplex::reset();
        $this->bridge->stop();
        (new Filesystem())->remove($this->directory);
    }

    /**
     * @param array<string, mixed> $after
     */
    private function set(array $after): void
    {
        $state = $this->state();
        $this->client->request('history', ['changes' => HistoryPatch::changes($state, $after)]);
        Settle::wait($this->client);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $state = $this->client->request('state');
        self::assertIsArray($state);

        return $state;
    }

    public function testAlignsAppliesVerifiesAndReverts(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        $this->set(['outputs.1.phase' => true, 'outputs.1.delay' => 12]);

        $rows = array_column($this->tuning->check()['rows'], 'flags', 'output');
        // An inverted high pass has no clear impulse polarity, align settles it
        self::assertContains('polarity unclear', $rows['Out2']);
        self::assertSame([], $rows['Out1']);

        $proposal = $this->tuning->align('low', 'high');
        self::assertTrue($proposal['invert']);
        self::assertEqualsWithDelta(-12.0, $proposal['delay'], 0.5);
        $session = $this->tuning->session();
        self::assertNotNull($session);
        $takes = $session->step('align')['takes'];
        $take = json_decode((string) file_get_contents($takes[0]), true, flags: \JSON_THROW_ON_ERROR);
        self::assertEqualsWithDelta($proposal['delay'], $take['align']['delay'], 0.005);
        self::assertSame($proposal['invert'], $take['align']['invert']);
        self::assertSame('auto', $proposal['region']);
        self::assertSame('auto', $take['align']['region']);
        self::assertGreaterThan(1.0, $proposal['loss_before']);
        self::assertSame([
            ['path' => 'outputs.1.delay', 'before' => 12, 'after' => 0],
            ['path' => 'outputs.1.phase', 'before' => true, 'after' => false],
        ], $proposal['changes']);

        self::assertSame(['outputs.1.delay' => 0, 'outputs.1.phase' => false], $this->tuning->apply('align'));
        $verify = $this->tuning->verify('align');
        self::assertLessThan(0.5, $verify['max']);
        // the planted fault is gone, so every third-octave band from 500 Hz to 2 kHz matches the prediction
        self::assertTrue($verify['pass']);
        self::assertSame(Tuning::ACCEPT_DB, $verify['limit']);

        // The backup was taken before the plant, so revert also clears it and keeps the crossover
        $this->set(['outputs.1.delay' => 7]);
        $this->tuning->revert();
        $state = $this->state();
        self::assertSame(0, $state['outputs'][1]['delay']);
        self::assertFalse($state['outputs'][1]['phase']);
        self::assertSame(10, $state['outputs'][1]['hpf']['slope']);
        self::assertSame([], $this->tuning->revert());
    }

    /**
     * The console measures while a browser applies: without the lock the take would write back the session it read
     * at its start, and revert() would miss what was applied.
     */
    public function testKeepEndsTheSessionWithItsChanges(): void
    {
        $session = $this->tuning->start(['rig' => 'laptop'], ['low' => [8]]);
        $this->tuning->touch(['outputs.0.gain'], fn () => $this->set(['outputs.0.gain' => 270]));

        $name = $this->tuning->keep();

        self::assertSame("session-$session->id.json", $name);
        self::assertStringContainsString('outputs.0.gain', (string) file_get_contents($this->directory.'/'.$name));
        self::assertFileExists($session->backup);
        self::assertSame(270, HistoryPatch::get($this->state(), 'outputs.0.gain'));
        self::assertNull($this->tuning->session());
        self::refused(fn () => $this->tuning->keep(), 'No tuning session');
        self::assertSame([], $this->tuning->start(['rig' => 'laptop'], ['low' => [8]])->touched);
    }

    public function testARunningStepRefusesEveryOther(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        $browser = new Tuning($this->client, $this->directory, new RigFactory(new FakeDuplex(new RecorderFactory())));
        $refused = 0;
        $this->tuning->check(progress: static function () use ($browser, &$refused): void {
            foreach ([static fn () => $browser->apply('align'), static fn () => $browser->revert(), static fn () => $browser->touch(['outputs.0.gain'], self::fail(...)), static fn () => $browser->discard()] as $step) {
                self::refused($step, 'Another step of this tuning session is running.', 409);
                ++$refused;
            }
        });
        self::assertGreaterThan(0, $refused);

        // The lock is free again
        $browser->touch(['outputs.0.gain'], static function (): void {});
        self::assertSame(['outputs.0.gain'], $this->tuning->session()?->touched);
    }

    public function testApplyAndRevertWaitForNoOtherMeasurement(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        (new Playback($this->client))->exclusive(function (): void {
            self::refused(fn () => $this->tuning->revert(), 'Another measurement is running on this bridge.', 409);
        });
    }

    public function testBandVerdictFailsOneBandOffByMoreThanTheLimit(): void
    {
        // four bands, 2 kHz 1.4 dB high: less the mean of 0.35 it lies 1.05 dB off
        $verdict = Tuning::bandVerdict(self::bands(['2kHz' => 1.4]), self::flat(), 900.0, 2100.0);

        self::assertFalse($verdict['pass']);
        self::assertSame('2kHz', $verdict['worst']);
        self::assertCount(4, $verdict['bands']);
        self::assertEqualsWithDelta(1.05, $verdict['bands'][3]['deviation'], 1e-9);
        self::assertEqualsWithDelta(0.35, $verdict['bandOffset'], 1e-9);
    }

    public function testBandVerdictPassesSmallDeviations(): void
    {
        $verdict = Tuning::bandVerdict(self::bands(['1.25kHz' => 0.3]), self::flat(), 900.0, 2100.0);

        self::assertTrue($verdict['pass']);
        self::assertSame('1.25kHz', $verdict['worst']);
    }

    public function testBandVerdictNeedsTwoBandsInRange(): void
    {
        $verdict = Tuning::bandVerdict(self::bands([]), self::flat(), 1500.0, 1700.0);

        self::assertNull($verdict['pass']);
        self::assertNull($verdict['worst']);
        self::assertCount(1, $verdict['bands']);
    }

    public function testBandVerdictIsInconclusiveWhenNoMicHeardTheBandsInRange(): void
    {
        // 1 kHz and 1.25 kHz are the only bands in range, and every mic read the floor there
        $verdict = Tuning::bandVerdict(self::bands(['1kHz' => Levels::FLOOR, '1.25kHz' => Levels::FLOOR]), self::flat(), 900.0, 1300.0);

        self::assertNull($verdict['pass']);
        self::assertNull($verdict['worst']);
        self::assertSame([], $verdict['bands']);
    }

    public function testBandVerdictLeavesFloorBandsOutOfTheOffsetAndTheCount(): void
    {
        // 2 kHz at the floor would shift the mean by 50 dB and fail every band
        $verdict = Tuning::bandVerdict(self::bands(['2kHz' => Levels::FLOOR]), self::flat(), 900.0, 2100.0);

        self::assertTrue($verdict['pass']);
        self::assertSame(['1kHz', '1.25kHz', '1.6kHz'], array_column($verdict['bands'], 'label'));
        self::assertEqualsWithDelta(0.0, $verdict['bandOffset'], 1e-9);
    }

    /**
     * Third-octave bands from 500 Hz to 4 kHz at 0 dB, with the given labels raised.
     *
     * @param array<string, float> $raised
     *
     * @return list<array{hz: float, label: string, db: float}>
     */
    private static function bands(array $raised): array
    {
        $bands = [];
        foreach (['500Hz' => 500.0, '630Hz' => 630.0, '800Hz' => 800.0, '1kHz' => 1000.0, '1.25kHz' => 1250.0, '1.6kHz' => 1600.0, '2kHz' => 2000.0, '2.5kHz' => 2500.0, '3.15kHz' => 3150.0, '4kHz' => 4000.0] as $label => $hz) {
            $bands[] = ['hz' => $hz, 'label' => $label, 'db' => $raised[$label] ?? 0.0];
        }

        return $bands;
    }

    private static function flat(): Response
    {
        $freqs = Response::grid();

        return new Response($freqs, array_fill(0, \count($freqs), 0.0));
    }

    public function testAlignRefusesAGroupWithoutAClearArrival(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        FakeDuplex::$gains = [1 => 0.0, 2 => 1.0];

        try {
            $this->tuning->align('low', 'high');
            self::fail('align accepted a group without an arrival');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Group low has no clear arrival', $e->getMessage());
        }
        $session = $this->tuning->session();
        self::assertNotNull($session);
        self::assertNull($session->step('align')['proposal'] ?? null);
    }

    public function testRepeatedAlignPassesTheGate(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        $this->set(['outputs.1.phase' => true, 'outputs.1.delay' => 12]);

        $proposal = $this->tuning->align('low', 'high', runs: 3);
        self::assertCount(3, $proposal['runs']);
        self::assertTrue($proposal['gate']);
        self::assertLessThanOrEqual(1.0, $proposal['half_width']);
        self::assertStringEndsWith(' 3 runs, a further run within ± 0.0 samples (95 % prediction, gate ± 3).', $proposal['summary']);
        self::assertSame([], $proposal['warnings']);
        self::assertTrue($proposal['invert']);
        self::assertEqualsWithDelta(-12.0, $proposal['delay'], 0.5);
        self::assertCount(3, $this->tuning->session()?->step('align')['takes'] ?? []);
    }

    public function testAlignWithChangingPolarityFailsTheGate(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        $this->set(['outputs.1.phase' => true, 'outputs.1.delay' => 12]);
        // The second take onward hears Out2 flipped back, as if a cable were swapped between runs
        $plays = 0;
        $progress = static function (string $line) use (&$plays): void {
            if (str_starts_with($line, 'Playing') && 2 === ++$plays) {
                FakeDuplex::$signs[2] = -1;
            }
        };

        $proposal = $this->tuning->align('low', 'high', $progress, 3);
        self::assertSame([true, false, false], array_column($proposal['runs'], 'invert'));
        self::assertFalse($proposal['invert']);
        self::assertFalse($proposal['gate']);
        self::assertCount(1, $proposal['warnings']);
        self::assertStringStartsWith('align does not repeat: ± ', $proposal['warnings'][0]);
        self::assertStringEndsWith(' samples over 3 runs (gate ± 3)', $proposal['warnings'][0]);
    }

    public function testAlignWithSpreadDelaysFailsTheGate(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        $this->set(['outputs.1.phase' => true, 'outputs.1.delay' => 12]);
        // Out2 arrives 6 samples later with every run, as if the mic moved between takes
        $plays = 0;
        $progress = static function (string $line) use (&$plays): void {
            if (str_starts_with($line, 'Playing')) {
                FakeDuplex::$delays[2] = 140.0 + 6 * $plays++;
            }
        };

        $proposal = $this->tuning->align('low', 'high', $progress, 3);
        self::assertSame([true, true, true], array_column($proposal['runs'], 'invert'));
        $delays = array_column($proposal['runs'], 'delay');
        self::assertEqualsWithDelta(-6.0, $delays[1] - $delays[0], 0.5);
        self::assertEqualsWithDelta(-6.0, $delays[2] - $delays[1], 0.5);
        self::assertEqualsWithDelta(array_sum($delays) / 3, $proposal['delay'], 0.01);
        // s = 6, t = 4.303 for 2 degrees of freedom, √(1 + 1/3): ± 29.8 samples
        self::assertEqualsWithDelta(29.8, $proposal['half_width'], 1.0);
        self::assertFalse($proposal['gate']);
        self::assertMatchesRegularExpression('/^align does not repeat: ± \d+\.\d samples over 3 runs \(gate ± 3\)$/u', $proposal['warnings'][0]);
    }

    public function testAlignNamesTheRunWithoutAClearArrival(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        $plays = 0;
        $progress = static function (string $line) use (&$plays): void {
            if (str_starts_with($line, 'Playing') && 2 === ++$plays) {
                FakeDuplex::$gains = [1 => 0.0, 2 => 1.0];
            }
        };

        try {
            $this->tuning->align('low', 'high', $progress, 3);
            self::fail('align accepted a run without an arrival');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('Run 2 of 3: Group low has no clear arrival', $e->getMessage());
        }
        $step = $this->tuning->session()?->step('align') ?? [];
        self::assertNull($step['proposal'] ?? null);
        self::assertCount(2, $step['takes'] ?? []);
    }

    public function testAlignTakesAGivenRegion(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        $this->set(['outputs.1.phase' => true, 'outputs.1.delay' => 12]);

        $proposal = $this->tuning->align('low', 'high', from: 500.0, to: 2000.0);
        self::assertEquals(['manual', 500, 2000, 1000], [$proposal['region'], $proposal['from'], $proposal['to'], $proposal['fx']]);
        self::assertStringStartsWith('Given region 500 to 2000 Hz, centre 1000 Hz. Shift high by ', $proposal['summary']);
        self::assertTrue($proposal['invert']);
        self::assertEqualsWithDelta(-12.0, $proposal['delay'], 0.5);
        $takes = $this->tuning->session()?->step('align')['takes'] ?? [];
        $take = json_decode((string) file_get_contents($takes[0]), true, flags: \JSON_THROW_ON_ERROR);
        self::assertEquals(['manual', 500, 2000], [$take['align']['region'], $take['align']['from'], $take['align']['to']]);
    }

    public function testAlignAndPhaseRefuseABadRegionBeforeAnySound(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);

        foreach ([[500.0, null], [5.0, 2000.0], [500.0, 900.0]] as [$from, $to]) {
            foreach (['align', 'phase'] as $step) {
                try {
                    $this->tuning->{$step}('low', 'high', from: $from, to: $to);
                    self::fail(\sprintf('%s accepted %s to %s', $step, var_export($from, true), var_export($to, true)));
                } catch (\InvalidArgumentException) {
                }
                self::assertSame([], $this->tuning->session()?->step($step)['takes'] ?? []);
            }
        }
    }

    public function testAlignRefusesRunsOutsideOneToTen(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);

        foreach ([0, Tuning::ALIGN_MAX_RUNS + 1] as $runs) {
            try {
                $this->tuning->align('low', 'high', runs: $runs);
                self::fail(\sprintf('align accepted %d runs', $runs));
            } catch (\InvalidArgumentException $e) {
                self::assertSame(\sprintf('Runs must be 1 to 10, got %d.', $runs), $e->getMessage());
            }
        }
        self::assertSame([], $this->tuning->session()?->step('align')['takes'] ?? []);
    }

    public function testApplyRefusesAValueChangedSinceTheProposal(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        $this->set(['outputs.1.delay' => 12]);
        $this->tuning->align('low', 'high');
        $this->set(['outputs.1.delay' => 3]);

        try {
            $this->tuning->apply('align');
            self::fail('Expected a conflict.');
        } catch (BridgeException $e) {
            self::assertSame(409, $e->getCode());
            self::assertStringContainsString('settings changed since the proposal', $e->getMessage());
        }
        self::assertSame(3, $this->state()['outputs'][1]['delay']);
        self::assertSame([], $this->tuning->session()?->touched);
    }

    /**
     * @param \Closure(): mixed $call
     */
    private static function refused(\Closure $call, string $message, ?int $code = null): void
    {
        try {
            $call();
            self::fail('Expected a refusal: '.$message);
        } catch (\InvalidArgumentException|BridgeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            if (null !== $code) {
                self::assertInstanceOf(BridgeException::class, $e);
                self::assertSame($code, $e->getCode());
            }
        }
    }

    public function testEditsAProposalBeforeApply(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        $this->set(['outputs.1.phase' => true, 'outputs.1.delay' => 12]);
        $proposal = $this->tuning->align('low', 'high');

        $edited = $this->tuning->edit('align', ['outputs.1.delay' => 6]);
        self::assertSame([
            ['path' => 'outputs.1.delay', 'before' => 12, 'after' => 6],
            ['path' => 'outputs.1.phase', 'before' => true, 'after' => false],
        ], $edited['changes']);
        self::assertSame(['outputs.1.delay'], $edited['edited']);
        self::assertStringContainsString('Edited by hand: 1 setting;', $edited['summary']);
        $apart = 0.0;
        foreach ($proposal['curves']['predicted']['freqs'] as $i => $hz) {
            if ($hz >= $proposal['from'] && $hz <= $proposal['to']) {
                $apart = max($apart, abs($edited['curves']['predicted']['db'][$i] - $proposal['curves']['predicted']['db'][$i]));
            }
        }
        // 6 samples are 45 degrees at the 1 kHz crossing, 0.88 dB off the proposed sum at most
        self::assertGreaterThan(0.5, $apart);

        self::assertSame(['outputs.1.delay' => 6, 'outputs.1.phase' => false], $this->tuning->apply('align'));
        // The room matches the edited prediction
        self::assertLessThan(0.5, $this->tuning->verify('align')['max']);

        $this->tuning->revert();
        $state = $this->state();
        self::assertSame(0, $state['outputs'][1]['delay']);
        self::assertFalse($state['outputs'][1]['phase']);
    }

    public function testEditRefusals(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        $this->set(['outputs.1.delay' => 12]);
        $this->tuning->align('low', 'high');
        // As the session file holds it, where 20.0 Hz reads back as 20
        $proposal = $this->tuning->session()?->step('align')['proposal'] ?? [];

        self::refused(fn () => $this->tuning->edit('align', ['outputs.0.gain' => 200]), 'is not part of the proposal of step align');
        self::refused(fn () => $this->tuning->edit('align', ['outputs.1.delay' => true]), 'outputs.1.delay takes a int, got bool');
        self::refused(fn () => $this->tuning->edit('align', ['outputs.1.delay' => 40000]), 'takes at most 32640 samples');
        self::refused(fn () => $this->tuning->edit('align', ['outputs.1.delay' => -1]), '0..65535', 400);

        // No values restore the proposal exactly
        $this->tuning->edit('align', ['outputs.1.delay' => 6]);
        $restored = $this->tuning->edit('align', []);
        self::assertSame($proposal['changes'], $restored['changes']);
        self::assertSame($proposal['curves'], $restored['curves']);
        self::assertSame($proposal['summary'], $restored['summary']);
        self::assertArrayNotHasKey('edited', $restored);

        $this->set(['outputs.1.delay' => 3]);
        self::refused(fn () => $this->tuning->edit('align', ['outputs.1.delay' => 6]), 'changed since the proposal', 409);
        $this->set(['outputs.1.delay' => 12]);
        $this->tuning->apply('align');
        self::refused(fn () => $this->tuning->edit('align', ['outputs.1.delay' => 6]), 'applied already', 409);
    }

    public function testApplyRefusesASecondApply(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
        $this->set(['outputs.1.delay' => 12]);
        $this->tuning->align('low', 'high');
        $this->tuning->apply('align');

        try {
            $this->tuning->apply('align');
            self::fail('Expected a conflict.');
        } catch (BridgeException $e) {
            self::assertSame(409, $e->getCode());
            self::assertStringContainsString('applied already', $e->getMessage());
        }
        self::assertSame(0, $this->state()['outputs'][1]['delay']);
    }

    /**
     * Out2's box stands 12 samples further away and has no delay to take off, so the proposal delays Out1, group A.
     */
    public function testAlignWarnsWhenItMovesAGroupAlignedBefore(): void
    {
        FakeDuplex::$delays = [1 => 140.0, 2 => 152.0];
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['mid' => [8], 'high' => [9], 'low' => [10]]);
        self::assertSame([], $this->tuning->align('mid', 'high')['warnings'], 'nothing was aligned before');

        $this->tuning->touch(['outputs.2.delay'], static function (): void {});
        $proposal = $this->tuning->align('mid', 'high');

        self::assertContains('outputs.0.delay', array_column($proposal['changes'], 'path'), 'Out1 moves');
        self::assertCount(1, $proposal['warnings']);
        self::assertStringContainsString('high arrives later than mid, so mid gets', $proposal['warnings'][0]);
        self::assertStringContainsString('alignment of mid with low', $proposal['warnings'][0]);
    }
}
