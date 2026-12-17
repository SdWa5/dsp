<?php

namespace App\Tests\Tuning;

use App\Bridge\BridgeClient;
use App\Bridge\HistoryPatch;
use App\Measurement\MicMatch;
use App\Measurement\RecorderFactory;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeDuplex;
use App\Tests\Support\FakeRecorderFactory;
use App\Tests\Support\TuningBase;
use App\Tuning\ComplexResponse;
use App\Tuning\RigFactory;
use App\Tuning\Settle;
use App\Tuning\TakeSet;
use App\Tuning\Tuning;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The tuning session with three mics on the laptop rig, FakeDuplex as the room: Out1 low pass and Out2 high pass,
 * Linkwitz-Riley 24 dB at 1 kHz, Out2 planted inverted and 12 samples late, both boxes 140 samples from mic 1.
 */
final class MultiMicTest extends TestCase
{
    private BridgeProcess $bridge;
    private BridgeClient $client;
    private string $directory;
    private Tuning $tuning;

    protected function setUp(): void
    {
        FakeDuplex::reset();
        FakeDuplex::$delays = [1 => 140.0, 2 => 140.0];
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-multi-mic-'.bin2hex(random_bytes(4));
        $this->bridge = new BridgeProcess();
        $this->client = new BridgeClient($this->bridge->socket);
        TuningBase::apply($this->client);
        $this->set([
            'outputs.0.lpf.freq' => 170, 'outputs.0.lpf.slope' => 10,
            'outputs.1.hpf.freq' => 170, 'outputs.1.hpf.slope' => 10,
            'outputs.1.phase' => true, 'outputs.1.delay' => 12,
        ]);
        $this->tuning = new Tuning($this->client, $this->directory, new RigFactory(new FakeDuplex(new RecorderFactory())));
    }

    protected function tearDown(): void
    {
        FakeDuplex::reset();
        $this->bridge->stop();
        (new Filesystem())->remove($this->directory);
    }

    public function testAlignSolvesEveryMicAndProposesFromTheFirst(): void
    {
        // Mic 2 hears Out2 3 samples later than Out1, mic 3 hears what mic 1 hears
        FakeDuplex::$mics[2] = ['delays' => [1 => 150.0, 2 => 153.0]];
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1, 'mic_channels' => [1, 2, 3]], ['low' => [8], 'high' => [9]]);

        $proposal = $this->tuning->align('low', 'high');

        self::assertTrue($proposal['invert']);
        self::assertEqualsWithDelta(-12.0, $proposal['delay'], 0.5);
        self::assertSame(['input 1', 'input 2', 'input 3'], array_column($proposal['mics'], 'mic'));
        self::assertSame([true, true, true], array_column($proposal['mics'], 'invert'));
        self::assertEqualsWithDelta(3.0, $proposal['mic_spread'], 0.6);
        self::assertStringContainsString(' Per mic input 1 ', $proposal['summary']);
        $take = json_decode((string) file_get_contents($this->lastTake('align')), true);
        self::assertIsArray($take);
        self::assertSame([1, 2, 3], $take['mic_inputs']);
        self::assertSame([1, 2, 3], $take['mic_channels']);
        self::assertCount(3, $take['align_mics']);
    }

    public function testPhaseSolvesEveryMic(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1, 'mic_channels' => [1, 2]], ['low' => [8], 'high' => [9]]);

        $proposal = $this->tuning->phase('low', 'high');

        self::assertSame(['input 1', 'input 2'], array_column($proposal['mics'], 'mic'));
        self::assertSame($proposal['mics'][0]['loss_before'], $proposal['loss_before']);
        self::assertStringContainsString(' Per mic input 1 ', $proposal['summary']);
    }

    public function testPhaseRefusesMicsThatDisagreeOnPolarity(): void
    {
        FakeDuplex::$mics[3] = ['signs' => [2 => -1]];
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1, 'mic_channels' => [1, 2, 3]], ['low' => [8], 'high' => [9]]);

        try {
            $this->tuning->phase('low', 'high');
            self::fail('Phase with opposite polarities was not refused.');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('The mics disagree on the polarity of high against low (input 1 inverted, input 2 inverted, input 3 not inverted)', $e->getMessage());
        }
        self::assertNull($this->tuning->session()?->step('phase')['proposal']);
    }

    public function testAlignRefusesMicsThatDisagreeOnPolarity(): void
    {
        FakeDuplex::$mics[3] = ['signs' => [2 => -1]];
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1, 'mic_channels' => [1, 2, 3]], ['low' => [8], 'high' => [9]]);

        try {
            $this->tuning->align('low', 'high');
            self::fail('Align with opposite polarities was not refused.');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('The mics disagree on the polarity of high against low (input 1 inverted, input 2 inverted, input 3 not inverted)', $e->getMessage());
        }
        // The refused take keeps every mic's solution
        $take = json_decode((string) file_get_contents($this->lastTake('align')), true);
        self::assertIsArray($take);
        self::assertSame([true, true, false], array_column($take['align_mics'], 'invert'));
        self::assertNull($this->tuning->session()?->step('align')['proposal']);
    }

    public function testARefusedRepeatDropsTheEarlierAlignProposal(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1, 'mic_channels' => [1, 2, 3]], ['low' => [8], 'high' => [9]]);
        self::assertTrue($this->tuning->align('low', 'high')['invert']);

        // The repeat hears Out2 inverted on mic 3 only, so the first proposal no longer stands
        FakeDuplex::$mics[3] = ['signs' => [2 => -1]];
        try {
            $this->tuning->align('low', 'high');
            self::fail('Align with opposite polarities was not refused.');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('The mics disagree on the polarity', $e->getMessage());
        }
        self::assertNull($this->tuning->session()?->step('align')['proposal']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Step align has no proposal.');
        $this->tuning->apply('align');
    }

    public function testASilentFirstMicOnARepeatDropsTheEarlierAlignProposal(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1, 'mic_channels' => [1, 2, 3]], ['low' => [8], 'high' => [9]]);
        self::assertTrue($this->tuning->align('low', 'high')['invert']);

        // The repeat hears nothing on mic 1, so it has no arrival to align and the first proposal no longer stands
        FakeDuplex::$mics[1] = ['gains' => [1 => 0.0, 2 => 0.0]];
        try {
            $this->tuning->align('low', 'high');
            self::fail('Align without an arrival on the first mic was not refused.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('has no clear arrival', $e->getMessage());
        }
        self::assertNull($this->tuning->session()?->step('align')['proposal']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Step align has no proposal.');
        $this->tuning->apply('align');
    }

    public function testCheckShowsTheMicMapFallbackBeforePlaying(): void
    {
        $tuning = new Tuning($this->client, $this->directory, new RigFactory(new FakeDuplex(new RecorderFactory()), null, new FakeRecorderFactory()));
        $tuning->start(['rig' => 'device', 'capture' => 'default', 'mic_channels' => [1, 2], 'mic_map' => ['out2' => 2], 'reference_input' => 3, 'settle' => 0.0], ['low' => [8], 'high' => [9]]);
        $lines = [];

        $result = $tuning->check(progress: static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $fallback = 'A shot plays an output of --mic-map, so this take records one mic per shot instead of inputs 1, 2.';
        self::assertContains($fallback, $result['warnings'] ?? []);
        self::assertSame(0, array_search($fallback, $lines, true));
        self::assertStringStartsWith('Playing ', $lines[1] ?? '');
    }

    public function testCheckReportsEveryMicAndRefusesOppositePolarities(): void
    {
        // Without the filters Out1 has a clear impulse, which mic 3 hears inverted
        $this->set(['outputs.0.lpf.slope' => 0, 'outputs.1.hpf.slope' => 0]);
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1, 'mic_channel' => 1, 'mic_channels' => '1,2'], ['low' => [8], 'high' => [9]]);

        $result = $this->tuning->check();
        self::assertSame(['input 2'], array_column($result['mics'] ?? [], 'mic'));
        self::assertSame(['Out1', 'Out2'], array_keys($result['spread'] ?? []));
        self::assertEqualsWithDelta(0.0, $result['spread']['Out1'] ?? 99.0, 0.01);

        FakeDuplex::$mics[2] = ['signs' => [1 => -1]];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The mics disagree on the polarity of Out1 (input 1 normal, input 2 inverted)');
        $this->tuning->check();
    }

    public function testEqFitsThePowerAverageOfTheMics(): void
    {
        // Mic 2 6 dB lower, mic 3 the same as mic 1: the average lies 10 log10(2.25 / 3) dB under mic 1
        FakeDuplex::$mics[2] = ['gains' => [1 => 0.5, 2 => 0.5]];
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1, 'mic_channels' => [1, 2, 3]], ['low' => [8], 'high' => [9]]);

        $proposal = $this->tuning->equalise('low');

        $take = TakeSet::read($this->lastTake('eq'));
        self::assertSame(3, $take->micCount());
        self::assertEqualsWithDelta(-6.0, $take->forMic(1)->levels[0]->rms - $take->levels[0]->rms, 0.1);
        $first = ComplexResponse::fromTransfer($take->transfers[0])->smoothed(1 / 12);
        $before = $proposal['curves']['before'];
        $checked = 0;
        foreach ($before['freqs'] as $i => $hz) {
            if ($hz >= 100.0 && $hz <= 600.0) {
                self::assertEqualsWithDelta(10 * log10(2.25 / 3), $before['db'][$i] - $first->at($hz), 0.05, \sprintf('at %.0f Hz', $hz));
                ++$checked;
            }
        }
        self::assertGreaterThan(10, $checked);
    }

    public function testTheMicMatchFileBringsMic2OntoMic1BeforeTheAverage(): void
    {
        // Mic 2 reads 2 dB above mic 1 everywhere; the file mic-match writes for it takes them off again
        FakeDuplex::$mics[2] = ['gains' => [1 => 10 ** (2 / 20), 2 => 10 ** (2 / 20)]];
        mkdir($this->directory, 0o775, true);
        $cal = $this->directory.'/match-in2.txt';
        $points = array_map(static fn (float $hz): array => ['hz' => $hz, 'label' => (string) $hz, 'db' => 2.0], [20.0, 1000.0, 20000.0]);
        file_put_contents($cal, MicMatch::file($points, ['mic-match of the test']));
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1, 'mic_channels' => [1, 2], 'cal' => ['2' => $cal]], ['low' => [8], 'high' => [9]]);

        $proposal = $this->tuning->equalise('low');

        $path = $this->lastTake('eq');
        $json = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($json);
        self::assertSame([2 => $cal], $json['cal']);
        $take = TakeSet::read($path);
        self::assertSame([1], array_keys($take->calibrations));
        $first = ComplexResponse::fromTransfer($take->transfers[0])->smoothed(1 / 12);
        $before = $proposal['curves']['before'];
        $checked = 0;
        foreach ($before['freqs'] as $i => $hz) {
            if ($hz >= 100.0 && $hz <= 600.0) {
                self::assertEqualsWithDelta(0.0, $before['db'][$i] - $first->at($hz), 0.05, \sprintf('at %.0f Hz', $hz));
                ++$checked;
            }
        }
        self::assertGreaterThan(10, $checked);
    }

    public function testOneMicWritesNoMicKeys(): void
    {
        $this->tuning->start(['rig' => 'laptop', 'seed' => 1], ['low' => [8], 'high' => [9]]);

        $result = $this->tuning->check();

        self::assertArrayNotHasKey('mics', $result);
        $take = json_decode((string) file_get_contents((string) $result['set']->files['json']), true);
        self::assertIsArray($take);
        self::assertSame(1, $take['mic_channel']);
        self::assertArrayNotHasKey('mic_channels', $take);
        self::assertArrayNotHasKey('mic_inputs', $take);
        self::assertArrayNotHasKey('mics', $take['shots'][0]);
        self::assertArrayNotHasKey('cal', $take);
        self::assertArrayNotHasKey('calibrations', $take);
    }

    private function lastTake(string $step): string
    {
        $takes = $this->tuning->session()?->step($step)['takes'] ?? [];
        self::assertNotSame([], $takes);

        return (string) $takes[\count($takes) - 1];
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
}
