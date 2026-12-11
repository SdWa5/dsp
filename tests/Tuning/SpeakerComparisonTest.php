<?php

namespace App\Tests\Tuning;

use App\Measurement\Response;
use App\Tuning\Report\SessionTakes;
use App\Tuning\Report\SpeakerComparisonSection;
use App\Tuning\SpeakerComparison;
use PHPUnit\Framework\TestCase;

final class SpeakerComparisonTest extends TestCase
{
    public function testMicColouringCancelsAndTheOutlierSinks(): void
    {
        $flat = static fn (float $db, float $tilt = 0.0): array => [[3.0, $db], [3.3, $db + $tilt], [3.6, $db]];
        $curves = [
            // The notebook mic adds +10 dB and a tilt to every speaker alike.
            'headset' => ['A' => $flat(0.0), 'B' => $flat(0.2), 'C' => $flat(3.0)],
            'notebook' => ['A' => $flat(10.0, 4.0), 'B' => $flat(10.2, 4.0), 'C' => $flat(13.0, 4.0)],
        ];

        $ranking = SpeakerComparison::rank($curves);

        self::assertSame(['B', 'A', 'C'], array_keys($ranking ?? []));
        self::assertEqualsWithDelta(3.0 - 3.2 / 3, $ranking['C'] ?? 0.0, 1e-9);
    }

    public function testSpecReferenceFavoursTheSpeakerOnSpec(): void
    {
        $tilt = static fn (float $db, float $mid): array => [[3.0, $db], [3.3, $db + $mid], [3.6, $db]];
        $curves = [
            // B and C share a +2 dB bump the flat spec lacks; the notebook mic adds +10 dB to all.
            'headset' => ['A' => $tilt(0.0, 0.0), 'B' => $tilt(0.0, 2.0), 'C' => $tilt(0.0, 2.0)],
            'notebook' => ['A' => $tilt(10.0, 0.0), 'B' => $tilt(10.0, 2.0), 'C' => $tilt(10.0, 2.0)],
        ];
        $spec = new Response([20.0, 20000.0], [0.0, 0.0]);

        self::assertSame('A', array_key_first(SpeakerComparison::rank($curves, $spec) ?? []));
        self::assertNotSame('A', array_key_first(SpeakerComparison::rank($curves) ?? []));
        self::assertEqualsWithDelta(4.0 / 9, SpeakerComparison::rank($curves, $spec)['A'] ?? 0.0, 1e-9);
    }

    public function testOneMicGivesNoRanking(): void
    {
        self::assertNull(SpeakerComparison::rank(['headset' => ['A' => [[3.0, 0.0]], 'B' => [[3.0, 1.0]]]]));
    }

    public function testMissingSpeakerIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SpeakerComparison::rank(['a' => ['A' => [[3.0, 0.0]], 'B' => [[3.0, 0.0]]], 'b' => ['A' => [[3.0, 0.0]]]]);
    }

    public function testSectionTablesAndRanksTakes(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-cmp-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $shot = static fn (string $label, float $db): array => ['label' => $label, 'points' => [[1000.0, $db, 0.0, 1.0], [2000.0, $db, 0.0, 1.0], [4000.0, $db, 0.0, 1.0]]];
        $files = [
            $dir.'/cmp-headset-1.json' => ['shots' => [$shot('Out1', 0.0), $shot('Out2', 2.0)]],
            $dir.'/cmp-notebook-1.json' => ['shots' => [$shot('Out1', 5.0), $shot('Out2', 7.0)]],
        ];
        try {
            foreach ($files as $path => $data) {
                file_put_contents($path, json_encode($data, \JSON_THROW_ON_ERROR));
            }
            $section = (new SpeakerComparisonSection())->build(new SessionTakes([$dir]));
        } finally {
            array_map('unlink', array_keys($files));
            rmdir($dir);
        }

        self::assertSame(['cmp-headset-1: Out1 −1.0 dB, Out2 +1.0 dB', 'cmp-notebook-1: Out1 −1.0 dB, Out2 +1.0 dB'], $section['list']);
        self::assertSame('Truest first, RMS deviation from the speaker average: Out1 1.0 dB, Out2 1.0 dB.', $section['result']);
    }

    public function testSectionRanksAgainstASpecFile(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-cmp-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $shot = static fn (string $label, float $db): array => ['label' => $label, 'points' => [[1000.0, $db, 0.0, 1.0], [2000.0, $db, 0.0, 1.0], [4000.0, $db, 0.0, 1.0]]];
        $files = [
            $dir.'/cmp-headset-1.json' => json_encode(['shots' => [$shot('Out1', 0.0), $shot('Out2', 2.0)]], \JSON_THROW_ON_ERROR),
            $dir.'/cmp-notebook-1.json' => json_encode(['shots' => [$shot('Out1', 5.0), $shot('Out2', 7.0)]], \JSON_THROW_ON_ERROR),
            $dir.'/speaker-spec.txt' => "20 0\n20000 0\n",
        ];
        try {
            foreach ($files as $path => $data) {
                file_put_contents($path, $data);
            }
            $takes = new SessionTakes([$dir]);
            $section = (new SpeakerComparisonSection())->build($takes);
        } finally {
            array_map('unlink', array_keys($files));
            rmdir($dir);
        }

        self::assertEqualsWithDelta(0.0, $takes->speakerSpec?->at(1000.0) ?? 99.0, 1e-9);
        self::assertStringStartsWith('Truest first, RMS deviation from the model spec: ', (string) $section['result']);
    }
}
