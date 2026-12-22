<?php

namespace App\Tests\Tuning\Report\Hall;

use App\Tuning\Report\Hall\HallDelays;
use App\Tuning\Report\Hall\HallHires;
use App\Tuning\Report\Hall\HallParamChecks;
use App\Tuning\Report\Hall\HallTakes;
use App\Tuning\Report\Hall\ParamChecksSection;
use PHPUnit\Framework\TestCase;

/**
 * The parameter checks on the committed fixture: one panel per parameter with a chart per mic, the slot colours,
 * the figures tables and the readings computed from the file; the loader and the smoothing they use.
 */
final class ParamChecksSectionTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../../../fixtures/hall-2026-12-16';

    public function testDrawsEveryParameterPerMic(): void
    {
        $checks = HallParamChecks::find([self::FIXTURE]);
        self::assertNotNull($checks);
        $section = new ParamChecksSection($checks, HallDelays::find([self::FIXTURE]));

        $built = $section->build(new HallTakes([self::FIXTURE]));

        self::assertSame(ParamChecksSection::ID, $built['id']);
        self::assertFalse($section->claims('stack-now-r1'));
        self::assertSame('The show base keeps its value in all 5 parameters, checked at 3 mics with 14 measured curves and 58 computed per mic.', $built['result']);
        self::assertStringContainsString('Computed equals measured within 0.03–0.28 dB in the figures of every measured variant.', $built['read']);
        self::assertStringContainsString('P3 (M2), 10 m on the axis', $built['read']);

        $panels = $built['panels'] ?? [];
        self::assertSame(['param-tops-eq', 'param-flexy-hpf', 'param-crossover', 'param-sub-split', 'param-skram-tuning'], array_column($panels, 'id'));
        foreach ($panels as $panel) {
            self::assertSame(3, substr_count($panel['svg'], '<g transform="translate(0 '), $panel['title']);
            foreach (['M1 dB', 'M2 dB', 'M3 dB'] as $axis) {
                self::assertStringContainsString('>'.$axis.'</text>', $panel['svg'], $panel['title']);
            }
            self::assertDoesNotMatchRegularExpression('/\b(NAN|INF)\b/', $panel['svg']);
            // the show value takes slot 1, the variants slots 2 and 3, the sweep is grey and thin
            $legend = $panel['legend'] ?? [];
            self::assertSame(['#257de0', '#f47230', '#00b894'], \array_slice(array_column($legend, 'color'), 0, 3), $panel['title']);
            self::assertSame(ParamChecksSection::COMPUTED, $legend[\count($legend) - 1]['color'] ?? null);
            self::assertStringContainsString('stroke="#cfcfcf" stroke-width="1"', $panel['svg']);
            self::assertStringContainsString('stroke="#257de0" stroke-width="2"', $panel['svg']);
            self::assertSame(['Variant', 'Figure', 'M1', 'M2', 'M3'], $panel['table']['head'] ?? []);
        }

        $tops = $panels[0];
        self::assertSame(
            [
                ['measured −6 dB (stack-now)', 'low-mid balance 315–630 Hz minus 1–4 kHz dB', '2.49', '1.90', '3.30'],
                ['measured −4 dB (tops-eq4, stack computed)', 'low-mid balance 315–630 Hz minus 1–4 kHz dB', '3.93', '3.36', '4.92'],
                ['measured −8 dB (tops-eq8, stack computed)', 'low-mid balance 315–630 Hz minus 1–4 kHz dB', '1.15', '0.55', '1.75'],
            ],
            $tops['table']['rows'],
        );
        self::assertStringContainsString('at the show −6 dB: M1 +2.5, M2 +1.9, M3 +3.3 dB; without the cut (computed 0 dB): M1 +6.9, M2 +6.2, M3 +8.2 dB.', $tops['read'] ?? '');
        self::assertStringContainsString('29.8 Hz adds +0.9, +0.9 and +1.2 dB (M1–M3) at 39.4 Hz', $panels[1]['read'] ?? '');
        self::assertStringContainsString('reference only, above Flexy\'s 200 Hz', implode(' ', array_column($panels[2]['legend'] ?? [], 'label')));
        self::assertStringContainsString('mean sum loss of 0.75–0.77 dB at its best tops delay, so the split moves the sum by at most 0.02 dB.', $panels[2]['read'] ?? '');
        self::assertStringContainsString('the best delay in its cycle, 7.55 ms, lowers the mean sum loss over the mics by only 0.11 dB.', $panels[2]['read'] ?? '');
        self::assertStringContainsString('within 0.09 dB (stack gap)', $panels[2]['read'] ?? '');
        self::assertStringContainsString('plays 4.8–5.9 dB quieter from 31.5 to 125 Hz', $panels[3]['read'] ?? '');
        self::assertSame(['separated at 49.6 Hz, computed', 'separated at 80.6 Hz, computed'], \array_slice(array_column($panels[3]['legend'] ?? [], 'label'), 1, 2));
        self::assertStringContainsString('+7.2 to +7.7 dB at 20 Hz, −6.7 to −4.0 dB at 25 Hz, −5.6 to −4.8 dB at 31.5 Hz, +3.5 to +4.8 dB at 160 Hz', $panels[4]['read'] ?? '');
        self::assertCount(5, $panels[4]['legend'] ?? []);
    }

    public function testNotesAFileWithoutKnownParameters(): void
    {
        $built = (new ParamChecksSection(new HallParamChecks(['other' => ['M1' => ['measured x' => ['curve' => [[20, 0]]]]]])))->build(new HallTakes([self::FIXTURE]));

        self::assertSame('The parameter checks file holds none of the parameters this section draws.', $built['note']);
        self::assertArrayNotHasKey('panels', $built);
    }

    public function testFindsNothingOrRefusesAnInvalidFile(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-params-'.bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            self::assertNull(HallParamChecks::find([$dir]));
            file_put_contents($dir.'/param-checks-2026-12-18.json', '{"tops-eq": {"M1": {"measured": 3}}}');
            $this->expectException(\UnexpectedValueException::class);
            $this->expectExceptionMessage('tops-eq M1');
            HallParamChecks::find([$dir]);
        } finally {
            @unlink($dir.'/param-checks-2026-12-18.json');
            rmdir($dir);
        }
    }

    public function testSmoothingKeepsTheLowEndAndAFlatCurve(): void
    {
        $hz = array_map(static fn (int $i): float => 20 * 2 ** ($i / 24), range(0, 240));
        $flat = HallHires::smooth($hz, array_fill(0, \count($hz), -3.0));
        foreach ($flat as $db) {
            self::assertEqualsWithDelta(-3.0, $db, 1e-9);
        }

        $ripple = array_map(static fn (int $i): float => 0 === $i % 2 ? 6.0 : 0.0, array_keys($hz));
        $smoothed = HallHires::smooth($hz, $ripple);
        foreach ($hz as $i => $f) {
            if ($f <= 100) {
                // 1/24 octave: the cells stay as they are
                self::assertSame($ripple[$i], $smoothed[$i]);
            } elseif ($f >= 1000) {
                // 1/6 octave and wider average the ripple to its power mean, within 1 dB
                self::assertEqualsWithDelta(10 * log10((1 + 10 ** 0.6) / 2), $smoothed[$i], 1.0);
            }
        }
    }
}
