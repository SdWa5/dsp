<?php

namespace App\Tests\Tuning\Report\Hall;

use App\Tuning\Report\Hall\HallDelays;
use App\Tuning\Report\Hall\HallTakes;
use App\Tuning\Report\Hall\StackPartsSection;
use PHPUnit\Framework\TestCase;

/**
 * The groups alone and the stack on the committed fixture: both panels, their readings from the takes and the
 * delays file, the calibration of the transfer, and the note when a set is missing.
 */
final class StackPartsSectionTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../../../fixtures/hall-2026-12-16';
    private const ROOT = __DIR__.'/../../../..';

    public function testDrawsTheGroupsAndTheStackBeforeAndAfter(): void
    {
        $section = new StackPartsSection(HallDelays::find([self::FIXTURE]), self::ROOT);

        $built = $section->build(new HallTakes([self::FIXTURE]));

        self::assertSame('stack-parts', $built['id']);
        self::assertFalse($section->claims('stack-wiz-aligned-r1'));
        self::assertSame('Measured at 3 mics: SKRAM alone, Flexy alone, tops alone, stack, and the stack before the wizard; 15 takes, no mic clips.', $built['result']);
        self::assertStringContainsString('at each mic on 18.12.', $built['read']);
        self::assertCount(15, $built['takes'] ?? []);

        $panels = $built['panels'] ?? [];
        self::assertSame([StackPartsSection::GROUPS, StackPartsSection::WIZARD], array_column($panels, 'id'));
        foreach ($panels as $panel) {
            // one plot per mic, M1 to M3, one under the other
            self::assertSame(3, substr_count($panel['svg'], '<g transform="translate(0 '), $panel['title']);
            foreach (['M1 dB', 'M2 dB', 'M3 dB'] as $axis) {
                self::assertStringContainsString('>'.$axis.'</text>', $panel['svg'], $panel['title']);
            }
            self::assertDoesNotMatchRegularExpression('/\b(NAN|INF)\b/', $panel['svg']);
        }
        self::assertSame(
            ['SKRAM alone (skram-both-wiz)', 'Flexy alone (flexy-both-wiz)', 'tops alone (tops-eq-wiz)', 'stack (stack-wiz-aligned)', 'γ² below 0.5'],
            array_column($panels[0]['legend'] ?? [], 'label'),
        );
        $groups = $panels[0]['read'] ?? '';
        self::assertStringContainsString('skram-both-wiz Out3, flexy-both-wiz Out4, tops-eq-wiz Out5+Out6, stack-wiz-aligned Out3–Out6, pink noise at −20 dB, 3 × 20 s each.', $groups);
        self::assertStringContainsString('Calibrated: M2 minus files/calibration/match-r1-in2.txt, M3 minus files/calibration/match-r1-in3.txt.', $groups);
        self::assertStringContainsString('stack-wiz-aligned was taken in the show base 2026-12-18-hall-tuned.', $groups);
        self::assertStringContainsString('skram-both-wiz: OUT3 delay 192 samples (show base 302); flexy-both-wiz: OUT4 polarity normal (show base inverted); tops-eq-wiz: OUT5/OUT6 delay 0 samples (show base 384).', $groups);
        self::assertStringContainsString('Mics: P1 (M1), 5 m on the stack axis; P3 (M2), 10 m on the axis;', $groups);
        self::assertStringContainsString('stack-raw-again Out1–Out6, stack-wiz-aligned Out3–Out6', $panels[1]['read'] ?? '');
    }

    public function testSubtractsTheCalibrationOfEachTake(): void
    {
        $root = sys_get_temp_dir().'/sdwa5-dsp-parts-'.bin2hex(random_bytes(4));
        mkdir($root.'/files/calibration', 0o777, true);
        // the file the takes name for input 2, flat at +3 dB
        file_put_contents($root.'/files/calibration/match-r1-in2.txt', "20 3\n20000 3\n");
        $takes = new HallTakes([self::FIXTURE]);
        $members = $takes->sets()['stack-wiz-aligned'];

        try {
            $calibrated = (new StackPartsSection(null, $root))->transfer($takes, $members, 2);
            $plain = (new StackPartsSection(null, $root))->transfer($takes, $members, 1);
        } finally {
            unlink($root.'/files/calibration/match-r1-in2.txt');
            rmdir($root.'/files/calibration');
            rmdir($root.'/files');
            rmdir($root);
        }

        $raw = $takes->setTransfer($members, 2);
        self::assertCount(\count($raw), $calibrated);
        foreach ($raw as $i => $band) {
            self::assertEqualsWithDelta($band['db'] - 3.0, $calibrated[$i]['db'], 1e-9);
        }
        // input 1 names no file and stays as measured
        self::assertSame($takes->setTransfer($members, 1), $plain);
    }

    public function testWithoutTheSetsTheSectionSaysWhichAreMissing(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-parts-'.bin2hex(random_bytes(4));
        mkdir($dir);
        copy(self::FIXTURE.'/skram-2.json', $dir.'/skram-2.json');

        try {
            $built = (new StackPartsSection(null, self::ROOT))->build(new HallTakes([$dir]));
        } finally {
            unlink($dir.'/skram-2.json');
            rmdir($dir);
        }

        self::assertSame('No takes of skram-both-wiz, flexy-both-wiz, tops-eq-wiz, stack-wiz-aligned, stack-raw-again in these directories.', $built['note']);
        self::assertArrayNotHasKey('panels', $built);
    }

    public function testWithoutADelaysFileTheMicsKeepTheirInputNames(): void
    {
        $built = (new StackPartsSection(null, self::ROOT))->build(new HallTakes([self::FIXTURE]));

        $read = $built['panels'][0]['read'] ?? '';
        self::assertStringContainsString('Mics: F1; F2; F3.', $read);
        self::assertStringContainsString('the other sets are taken before later wizard steps', $read);
        self::assertStringContainsString('>F1 dB</text>', $built['panels'][0]['svg'] ?? '');
    }
}
