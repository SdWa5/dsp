<?php

namespace App\Tests\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\HistoryPatch;
use App\Measurement\RecorderFactory;
use App\Protocol\Scale;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeDuplex;
use App\Tests\Support\TuningBase;
use App\Tuning\RigFactory;
use App\Tuning\Session;
use App\Tuning\Settle;
use App\Tuning\Tuning;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Steps 2, 3, 4, 6 and 7 on the simulated device with FakeDuplex as the room, both boxes 140 samples from the
 * mic, every PEQ band of Out1 and Out2 bypassed at the start.
 */
final class TuningStepsTest extends TestCase
{
    private BridgeProcess $bridge;
    private BridgeClient $client;
    private string $directory;
    private Tuning $tuning;

    protected function setUp(): void
    {
        FakeDuplex::reset();
        FakeDuplex::$delays = [1 => 140.0, 2 => 140.0];
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-steps-'.bin2hex(random_bytes(4));
        $this->bridge = new BridgeProcess();
        $this->client = new BridgeClient($this->bridge->socket);
        TuningBase::apply($this->client);
        $after = ['outputs.0.eq_bypass' => false, 'outputs.1.eq_bypass' => false];
        foreach ([0, 1] as $i) {
            foreach (range(0, 6) as $n) {
                $after["outputs.$i.peq.$n.bypass"] = true;
            }
        }
        $this->set($after);
        $this->tuning = new Tuning($this->client, $this->directory, new RigFactory(new FakeDuplex(new RecorderFactory())));
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);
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
        $state = $this->client->request('state');
        self::assertIsArray($state);
        $this->client->request('history', ['changes' => HistoryPatch::changes($state, $after)]);
        Settle::wait($this->client);
    }

    /**
     * A peak of $db at 1 kHz, Q 2, on band $n of the outputs.
     *
     * @param list<int> $outputs
     */
    private function peak(array $outputs, int $n, float $db): void
    {
        $after = [];
        foreach ($outputs as $i) {
            $after += [
                "outputs.$i.peq.$n.type" => 0,
                "outputs.$i.peq.$n.freq" => Scale::hzToIndex(1000.0),
                "outputs.$i.peq.$n.q" => Scale::qToIndex(2.0),
                "outputs.$i.peq.$n.gain" => Scale::dbToPeqGain($db),
                "outputs.$i.peq.$n.bypass" => false,
            ];
        }
        $this->set($after);
    }

    /**
     * @param array<string, mixed> $proposal
     *
     * @return array<string, mixed> path => after
     */
    private static function after(array $proposal): array
    {
        return array_column((array) $proposal['changes'], 'after', 'path');
    }

    public function testTheBandSplit(): void
    {
        $session = new Session('x', [], ['low' => [8]], 'backup.json', bands: [4, 1, 2]);
        self::assertSame([0, 1, 2, 3], $session->bandIndices('group'));
        self::assertSame([4], $session->bandIndices('allpass'));
        self::assertSame([5, 6], $session->bandIndices('system'));
        $this->expectException(\InvalidArgumentException::class);
        new Session('x', [], ['low' => [8]], 'backup.json', bands: [4, 4, 2]);
    }

    public function testGainsAndGroupEqCutAPeak(): void
    {
        self::assertSame(['low' => ['Out1' => 0.0], 'high' => ['Out2' => 0.0]], $this->tuning->gains());

        // A peak on a system band is part of the measurement, which the group bands then cut
        $this->peak([0], 5, 6.0);
        $proposal = $this->tuning->equalise('low');
        $after = self::after($proposal);
        self::assertArrayNotHasKey('outputs.0.peq.5.gain', $after);
        self::assertEqualsWithDelta(1000.0, Scale::indexToHz((int) $after['outputs.0.peq.0.freq']), 150.0);
        self::assertLessThan(-4.0, Scale::peqGainToDb((int) $after['outputs.0.peq.0.gain']));

        $this->tuning->apply('eq');
        self::assertLessThan(1.0, $this->tuning->verify('eq')['max']);
    }

    public function testGroupEqKeepsAnAllpassOnAnyOutput(): void
    {
        $this->tuning->discard();
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['both' => [8, 9]]);
        // A system band peak gives the group EQ something to cut
        $this->peak([0, 1], 5, 6.0);
        $this->set(['outputs.1.peq.0.type' => 5, 'outputs.1.peq.0.freq' => Scale::hzToIndex(1000.0), 'outputs.1.peq.0.bypass' => false]);
        $proposal = $this->tuning->equalise('both');

        $touched = array_filter(array_keys(self::after($proposal)), static fn (string $path): bool => str_starts_with($path, 'outputs.0.peq.0.') || str_starts_with($path, 'outputs.1.peq.0.'));
        self::assertSame([], array_values($touched));
        self::assertStringContainsString('Band 1 of Out2 holds a first-order allpass', implode(' ', $proposal['warnings']));
    }

    public function testLevelMatchesTheQuieterGroup(): void
    {
        $this->set(['outputs.1.gain' => Scale::dbToGain(-6.0)]);
        $after = self::after($this->tuning->level('low', 'high'));

        self::assertEqualsWithDelta(0.0, Scale::gainToDb((int) $after['outputs.1.gain']), 0.5);
        self::assertSame(1, $after['outputs.1.comp.ratio']);
        self::assertArrayNotHasKey('outputs.0.gain', $after);
    }

    /**
     * Out1 low pass LK-24 and Out2 high pass BW-18 at the same frequency, whose phases differ across the crossing.
     *
     * @param array<string, mixed> $more further changes
     */
    private function mismatchedCrossover(array $more = []): void
    {
        $this->set([
            'outputs.0.lpf.freq' => 170, 'outputs.0.lpf.slope' => 10,
            'outputs.1.hpf.freq' => 170, 'outputs.1.hpf.slope' => 6,
        ] + $more);
    }

    public function testLevelEditMovesThePrediction(): void
    {
        $this->set(['outputs.1.gain' => Scale::dbToGain(-6.0)]);
        $proposed = $this->tuning->level('low', 'high');
        $edited = $this->tuning->edit('level', ['outputs.1.gain' => Scale::dbToGain(-3.0)]);

        // The session file reads 20.0 back as 20
        self::assertEquals($proposed['curves']['predicted']['freqs'], $edited['curves']['predicted']['freqs']);
        foreach ($proposed['curves']['predicted']['db'] as $i => $db) {
            self::assertEqualsWithDelta(3.0, $db - $edited['curves']['predicted']['db'][$i], 0.05);
        }
    }

    public function testPhaseProposesAnAllpassForMismatchedCrossovers(): void
    {
        $this->mismatchedCrossover();
        $proposal = $this->tuning->phase('low', 'high');

        self::assertStringContainsString('match them first', implode(' ', $proposal['warnings']));
        self::assertLessThan($proposal['loss_before'] - 0.1, $proposal['loss_after']);
        $types = array_filter(self::after($proposal), static fn (string $path): bool => str_ends_with($path, '.peq.3.type'), \ARRAY_FILTER_USE_KEY);
        self::assertCount(1, $types);
        self::assertContains(reset($types), [5, 6]);
    }

    public function testPhaseKeepsTheAllpassInsideAGivenRegion(): void
    {
        $this->mismatchedCrossover();
        $proposal = $this->tuning->phase('low', 'high', from: 500.0, to: 2000.0);

        self::assertEquals(['manual', 500, 2000], [$proposal['region'], $proposal['from'], $proposal['to']]);
        self::assertStringStartsWith('Given region 500 to 2000 Hz, centre 1000 Hz. ', $proposal['summary']);
        self::assertLessThan($proposal['loss_before'] - 0.1, $proposal['loss_after']);
        $freqs = array_filter(self::after($proposal), static fn (string $path): bool => str_ends_with($path, '.freq'), \ARRAY_FILTER_USE_KEY);
        self::assertCount(1, $freqs);
        self::assertGreaterThanOrEqual(500.0, Scale::indexToHz(reset($freqs)));
        self::assertLessThanOrEqual(2000.0, Scale::indexToHz(reset($freqs)));
        $takes = $this->tuning->session()?->step('phase')['takes'] ?? [];
        $take = json_decode((string) file_get_contents($takes[0]), true, flags: \JSON_THROW_ON_ERROR);
        self::assertEquals(['manual', 500, 2000], [$take['phase']['region'], $take['phase']['from'], $take['phase']['to']]);
        self::assertArrayNotHasKey('predicted', $take['phase']);
        self::assertSame('auto', $this->tuning->phase('low', 'high')['region']);
    }

    public function testPhaseReplacesTheBandItMeasured(): void
    {
        $this->mismatchedCrossover();
        $this->peak([0, 1], 3, -6.0);
        $proposal = $this->tuning->phase('low', 'high');

        self::assertStringContainsString('which the allpass replaces', implode(' ', $proposal['warnings']));
        $this->tuning->apply('phase');
        self::assertLessThan(0.5, $this->tuning->verify('phase')['max']);
    }

    public function testPhaseRefusesAPassFilterInItsBand(): void
    {
        $this->mismatchedCrossover(['outputs.1.peq.3.type' => 4, 'outputs.1.peq.3.bypass' => false]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('holds a high pass');
        $this->tuning->phase('low', 'high');
    }

    public function testSystemEqUsesTheSystemBands(): void
    {
        $this->peak([0, 1], 0, 6.0);
        $after = self::after($this->tuning->system());

        self::assertLessThan(-4.0, Scale::peqGainToDb((int) $after['outputs.0.peq.5.gain']));
        self::assertSame($after['outputs.0.peq.5.gain'], $after['outputs.1.peq.5.gain']);
        self::assertArrayNotHasKey('outputs.0.peq.0.gain', $after);
        self::assertCount(1, $this->tuning->session()?->step('system')['takes'] ?? []);
    }

    public function testSystemStartsAnewAfterAWrite(): void
    {
        $this->peak([0, 1], 0, 6.0);
        $this->tuning->system();
        $this->tuning->apply('system');
        $proposal = $this->tuning->system();

        self::assertCount(1, $this->tuning->session()?->step('system')['takes'] ?? []);
        foreach ((array) $proposal['changes'] as $change) {
            $path = (string) $change['path'];
            self::assertStringEndsNotWith('.bypass', $path);
            if (preg_match('/\.(gain|freq|q)$/', $path)) {
                self::assertLessThanOrEqual(3, abs((int) $change['after'] - (int) $change['before']), $path);
            }
        }
    }
}
