<?php

namespace App\Tests\Tuning;

use App\Tuning\SessionReport;
use PHPUnit\Framework\TestCase;

final class SessionReportTest extends TestCase
{
    public function testFlatPointsStayFlat(): void
    {
        foreach (SessionReport::smoothed(self::shot(static fn (int $i): float => 0.0)) as [, $db]) {
            self::assertEqualsWithDelta(0.0, $db, 1e-9);
        }
    }

    public function testOnePeakIsPowerAveragedOverFivePoints(): void
    {
        $peak = 300;
        $smoothed = SessionReport::smoothed(self::shot(static fn (int $i): float => $i === $peak ? 10.0 : 0.0));
        $x = log10(self::hz($peak));
        $at = array_values(array_filter($smoothed, static fn (array $p): bool => abs($p[0] - $x) < 1e-9));

        self::assertCount(1, $at);
        self::assertEqualsWithDelta(10 * log10((4 + 10) / 5), $at[0][1], 1e-9);
        self::assertEqualsWithDelta(4.47, $at[0][1], 0.01);

        $neighbour = log10(self::hz($peak + 3));
        $outside = array_values(array_filter($smoothed, static fn (array $p): bool => abs($p[0] - $neighbour) < 1e-9));
        self::assertEqualsWithDelta(0.0, $outside[0][1], 1e-9);
    }

    public function testKeepsOnlyOneToEightKilohertz(): void
    {
        $smoothed = SessionReport::smoothed(self::shot(static fn (int $i): float => 0.0));
        $xs = array_column($smoothed, 0);
        self::assertNotEmpty($xs);

        self::assertGreaterThanOrEqual(log10(990), min($xs));
        self::assertLessThanOrEqual(log10(8080), max($xs));
        self::assertCount(145, $smoothed);
    }

    public function testShotWithoutPointsFallsBackToBands(): void
    {
        $bands = [];
        foreach ([800, 1000, 1250, 1600, 2000, 2500, 3150, 4000, 5000, 6300, 8000, 10000] as $hz) {
            $bands[] = ['hz' => (float) $hz, 'label' => (string) $hz, 'db' => -1.0];
        }

        $smoothed = SessionReport::smoothed(['transfer' => ['bands' => $bands]]);

        self::assertCount(10, $smoothed);
        self::assertSame([log10(1000), -1.0], $smoothed[0]);
    }

    public function testSetupNamesTheExcitation(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-setup-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $take = ['rig' => 'laptop', 'level' => -20, 'periods' => 3, 'rate' => 48000, 'seed' => 1, 'shots' => []];
        $files = [
            $dir.'/full-1.json' => $take,
            $dir.'/full-2.json' => $take,
            $dir.'/quiet.json' => ['level' => -26] + $take,
        ];

        try {
            foreach ($files as $path => $data) {
                file_put_contents($path, json_encode($data, \JSON_THROW_ON_ERROR));
            }
            $setup = (new SessionReport([$dir]))->setup();
        } finally {
            array_map('unlink', array_keys($files));
            rmdir($dir);
        }

        self::assertSame('Every take played periodic pink noise (65536-sample period, 1.37 s, seed 1) at −20 dBFS RMS, quiet at −26 dBFS; 3 periods analysed per shot at 48 kHz.', $setup);
    }

    public function testFakeTwoWayHasAFlatSum(): void
    {
        $sections = array_column((new SessionReport([\dirname(__DIR__).'/fixtures/home-bose']))->sections(), null, 'id');
        $result = $sections['two-way']['result'];
        self::assertIsString($result);
        self::assertStringContainsString('−6.0 dB at 2520 Hz', $result);
        self::assertSame(1, preg_match('/within ±([0-9.]+) dB/', $result, $match));
        self::assertLessThanOrEqual(0.1, (float) $match[1]);
    }

    public function testNotebookSpeakersReportTheCoherentRangePerSpeaker(): void
    {
        $sections = array_column((new SessionReport([\dirname(__DIR__).'/fixtures/home-laptop-speakers']))->sections(), null, 'id');
        self::assertSame('Headset mic: Out1 coherent from 1kHz to 5kHz, Out2 from 800Hz to 2kHz, both together from 800Hz to 5kHz.', $sections['notebook-speakers']['result']);
        self::assertSame(['Headset mic', 'Built-in mic'], array_column($sections['notebook-speakers']['panels'] ?? [], 'title'));
        foreach ($sections['notebook-speakers']['panels'] ?? [] as $panel) {
            self::assertStringContainsString('<g transform="translate(0 ', $panel['svg'], 'zoom chart under the plot');
        }
    }

    public function testNotebookSpeakersNoteMissingTakes(): void
    {
        $sections = array_column((new SessionReport([\dirname(__DIR__).'/fixtures/home-matrix']))->sections(), null, 'id');
        self::assertSame('No notebook-headset-* and notebook-internal-* takes in these directories.', $sections['notebook-speakers']['note']);
    }

    public function testSpeakerMicMatrixPlotsOnePanelPerMic(): void
    {
        $fixtures = \dirname(__DIR__).'/fixtures';
        $sections = array_column((new SessionReport(["$fixtures/home-bose-c", "$fixtures/home-laptop-speakers", "$fixtures/home-matrix"]))->sections(), null, 'id');
        $matrix = $sections['speaker-mic-matrix'];
        self::assertNull($matrix['note']);
        self::assertSame(['Headset mic', 'Built-in mic'], array_column($matrix['panels'] ?? [], 'title'));
        foreach ($matrix['panels'] ?? [] as $panel) {
            // the main chart and the zoom group below it
            self::assertStringContainsString('<svg', $panel['svg']);
            self::assertStringContainsString('<g transform="translate(0 ', $panel['svg']);
        }
        self::assertSame('All speakers over the Bose alone at 1 to 4 kHz: headset mic +7.7 dB, built-in mic +21.2 dB.', $matrix['result']);
    }

    public function testCrossoverPlotsOnePanelPerTest(): void
    {
        $sections = array_column((new SessionReport([\dirname(__DIR__).'/fixtures/home-crossover']))->sections(), null, 'id');
        $crossover = $sections['crossover'];
        self::assertNull($crossover['note']);
        self::assertSame(['Crossover', 'Polarity', 'Delay'], array_column($crossover['panels'] ?? [], 'title'));
        foreach ($crossover['panels'] ?? [] as $panel) {
            self::assertStringContainsString('<g transform="translate(0 ', $panel['svg']);
        }
        self::assertSame('Sum at 1 to 4 kHz against the crossover alone: polarity flip −1.8 dB, fixed +0.2 dB; delay −0.2 dB, fixed +0.0 dB.', $crossover['result']);
    }

    public function testCrossoverNotesMissingTakes(): void
    {
        $sections = array_column((new SessionReport([\dirname(__DIR__).'/fixtures/home-matrix']))->sections(), null, 'id');
        self::assertSame('No crossover takes in these directories.', $sections['crossover']['note']);
    }

    public function testSpeakerMicMatrixNotesMissingTakes(): void
    {
        $sections = array_column((new SessionReport([\dirname(__DIR__).'/fixtures/home-laptop-speakers']))->sections(), null, 'id');
        self::assertSame('No matrix takes in these directories.', $sections['speaker-mic-matrix']['note']);
    }

    public function testFullTakesOfAnotherSpotPlotAsArrivals(): void
    {
        $sections = array_column((new SessionReport([\dirname(__DIR__).'/fixtures/home-bose-c']))->sections(), null, 'id');
        self::assertNull($sections['arrivals']['note']);
        self::assertStringContainsString('<svg', (string) $sections['arrivals']['svg']);
    }

    public function testLegacyTakeWithoutAnAlignSolutionIsOmitted(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-legacy-align-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $path = $dir.'/c1-xo-1.json';
        $take = json_decode((string) file_get_contents(\dirname(__DIR__).'/fixtures/home-bose/c1-xo-1.json'), true, flags: \JSON_THROW_ON_ERROR);
        unset($take['align']);

        try {
            file_put_contents($path, json_encode($take, \JSON_THROW_ON_ERROR));
            $sections = array_column((new SessionReport([$dir]))->sections(), null, 'id');
        } finally {
            @unlink($path);
            rmdir($dir);
        }

        self::assertNull($sections['align']['svg']);
        self::assertStringContainsString('No align solution in c1-xo-1.', (string) $sections['align']['note']);
    }

    public function testRepeatabilityFailsAboveHalfADecibel(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-a2-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $fixtures = \dirname(__DIR__).'/fixtures/home-bose';
        copy("$fixtures/a2-full-1.json", "$dir/a2-full-1.json");
        $take = json_decode((string) file_get_contents("$fixtures/a2-full-2.json"), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($take['shots'][0]['transfer']['bands'] as $i => $band) {
            if ('1.6kHz' === $band['label']) {
                $take['shots'][0]['transfer']['bands'][$i]['db'] += 0.6;
            }
        }
        file_put_contents("$dir/a2-full-2.json", json_encode($take, \JSON_THROW_ON_ERROR));

        try {
            $result = (new SessionReport([$dir]))->sections()[0]['result'];
        } finally {
            array_map('unlink', glob("$dir/*.json") ?: []);
            rmdir($dir);
        }

        self::assertIsString($result);
        self::assertStringContainsString('the 2 takes', $result);
        self::assertStringContainsString(': fail at 1.6kHz,', $result);
    }

    /**
     * A shot on the 1/48-octave grid from ca. 20 Hz to 20 kHz, dB by point index.
     *
     * @param \Closure(int): float $db
     *
     * @return array{points: list<array{float, float, float, float}>}
     */
    private static function shot(\Closure $db): array
    {
        $points = [];
        for ($i = 0; $i < 480; ++$i) {
            $points[] = [self::hz($i), $db($i), 0.0, 1.0];
        }

        return ['points' => $points];
    }

    private static function hz(int $i): float
    {
        return 19.6875 * 2 ** ($i / 48);
    }
}
