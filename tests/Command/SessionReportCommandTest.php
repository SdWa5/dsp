<?php

namespace App\Tests\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * sdwa5-dsp:session-report on the session A fixtures and on a directory without takes.
 */
final class SessionReportCommandTest extends KernelTestCase
{
    public function testSessionAWritesEveryPlot(): void
    {
        $out = sys_get_temp_dir().'/sdwa5-dsp-sessions-'.bin2hex(random_bytes(4)).'.html';

        try {
            $status = $this->tester()->execute(['dirs' => ['tests/fixtures/home-bose'], '--out' => $out]);
            $html = (string) file_get_contents($out);
        } finally {
            @unlink($out);
        }

        self::assertSame(Command::SUCCESS, $status);
        foreach (['Repeatability (A2)', 'Planted cut (A3)', 'Arrivals', 'Fake 2-way', 'Align per take', 'Verify per case', 'Mic channels'] as $title) {
            self::assertStringContainsString($title, $html);
        }
        self::assertStringContainsString('Every take played periodic pink noise', $html);
        // decided statistics names
        foreach (['±1 SD band', '± √2 · s band', 'acceptance band', 'random error band of γ²', 'evaluated range'] as $name) {
            self::assertStringContainsString($name, $html);
        }
        // A2, A3 and Mic channels draw their zoom chart inside the same SVG
        self::assertSame(7, substr_count($html, '<svg'));
        self::assertDoesNotMatchRegularExpression('/\b(NAN|INF)\b/', $html);
        // result lines equal the hand table of docs/measurements.md
        $results = [];
        foreach (['repeatability', 'cut', 'mic-channels'] as $id) {
            preg_match('/id="'.$id.'".*?<p class="result">(.*?)<\/p>/s', $html, $match);
            $results[$id] = $match[1] ?? '';
        }
        foreach (['0.20 dB', '0.17 samples', ': pass,'] as $part) {
            self::assertStringContainsString($part, $results['repeatability']);
        }
        self::assertStringContainsString('within 0.22 dB', $results['cut']);
        self::assertStringContainsString(': pass,', $results['cut']);
        self::assertStringContainsString('(worst at 1.6 kHz)', $results['cut']);
        self::assertStringContainsString('headset 0.996 to 0.999', $results['mic-channels']);
        // The page top and every section fold their method; the sections without takes in this directory are left out.
        self::assertSame(substr_count($html, '<section class="band" id="') + 1, substr_count($html, '<details class="method">'));
        foreach (['speaker-comparison', 'notebook-speakers', 'crossover'] as $id) {
            self::assertStringNotContainsString("id=\"$id\"", $html);
        }
        // the results come first and keep the failed case
        preg_match_all('/<section class="band chapter" id="([^"]*)"/', $html, $chapters);
        self::assertSame(['chapter-results', 'chapter-rig', 'chapter-alignment', 'chapter-context'], $chapters[1]);
        $table = explode('</section>', explode('id="chapter-results"', $html)[1])[0];
        self::assertStringContainsString('<a href="#repeatability">Repeatability (A2)</a>', $table);
        self::assertStringContainsString('samples from the tape-measure prediction', $table);
        self::assertStringContainsString('of its group&#039;s mean (95 %)', $table);

        $twoWay = explode('<section', explode('id="two-way"', $html)[1])[0];
        self::assertSame(1, substr_count($twoWay, '<svg'));
        self::assertStringContainsString('±1 SD band', $twoWay);
        self::assertStringContainsString('Measured c1-xo minus a2-full', $twoWay);
        self::assertStringContainsString('Sum ±1 SD band', $twoWay);
        self::assertStringContainsString('sum +0.1 dB (theory', $twoWay);
        // the corner mark in both charts and two zoom links
        self::assertSame(4, substr_count($twoWay, 'stroke-dasharray="4 4"'));
        // the zoom chart as high as the chart above it, 360 + 360
        self::assertStringContainsString('height="720" viewBox="0 0 860 720"', $twoWay);
        self::assertStringContainsString('<script src="charts.js"></script>', $html);
        // the full-range axis ends at 20k, and the given y range −40 to 6 gets nice steps with a grid line at 0
        self::assertMatchesRegularExpression('~>\s*20k\s*<~', $twoWay);
        self::assertMatchesRegularExpression('~text-anchor="end"[^>]*>\s*0\s*<~', $twoWay);
        self::assertMatchesRegularExpression('~text-anchor="end"[^>]*>\s*10\s*<~', $twoWay);
        self::assertSame(7, substr_count($html, '<svg'));

        $align = explode('id="align"', $html)[1];
        $align = explode('<section', $align)[0];
        // c1-xo-1 to 3 solve, so their group gets one prediction band
        self::assertSame(3, substr_count($align, '<circle'));
        self::assertStringNotContainsString('no clear arrival', $align);
        self::assertStringContainsString('95 % prediction band', $align);

        $arrivals = explode('<section', explode('id="arrivals"', $html)[1])[0];
        // a2-full-1 to 5 and c1-xo-1 to 3, by onset and by peak
        self::assertSame(16, substr_count($arrivals, '<circle'));
        self::assertStringNotContainsString('first sound -', $arrivals);
    }

    public function testTakesUseTheirPositionsGeometry(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-p2-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $raw = [];
        foreach ([1, 2, 3] as $run) {
            $take = (string) file_get_contents("tests/fixtures/home-bose/c1-xo-$run.json");
            file_put_contents("$dir/p2-align-$run.json", $take);
            $shots = json_decode($take, true, flags: \JSON_THROW_ON_ERROR)['shots'];
            $raw[$run] = $shots[1]['transfer']['onset'] - $shots[0]['transfer']['onset'];
        }
        // both mic readings 134 cm, so P2 predicts no offset
        $geometry = json_decode((string) file_get_contents('tests/fixtures/home-bose/geometry.json'), true, flags: \JSON_THROW_ON_ERROR);
        $geometry['measured']['mic.to_woofer.out1']['value'] = 134;
        $geometry['measured']['mic.to_woofer.out2']['value'] = 134;
        file_put_contents("$dir/geometry-p2.json", json_encode($geometry, \JSON_THROW_ON_ERROR));
        $out = "$dir/out.html";

        try {
            $status = $this->tester()->execute(['dirs' => [$dir], '--out' => $out]);
            $html = (string) file_get_contents($out);
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }

        self::assertSame(Command::SUCCESS, $status);
        $arrivals = explode('<section', explode('id="arrivals"', $html)[1])[0];
        self::assertMatchesRegularExpression('/p2-align [+−]\d+\.\d ± \d+\.\d samples \(3 takes\)/u', $arrivals);
        self::assertStringContainsString('p2-* takes +0 samples', $arrivals);
        foreach ($raw as $run => $onset) {
            self::assertSame(1, preg_match("/p2-align-$run: first sound ([+−]\\d+)/u", $arrivals, $match));
            self::assertEqualsWithDelta($onset, (float) str_replace('−', '-', $match[1]), 2.0);
        }
        // three runs solve, so their group gets one prediction band
        $align = explode('<section', explode('id="align"', $html)[1])[0];
        self::assertStringContainsString('95 % prediction band', $align);
    }

    public function testListsATakeWithoutAClearArrival(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-lost-'.bin2hex(random_bytes(4));
        mkdir($dir);
        copy('tests/fixtures/home-bose/c1-xo-1.json', "$dir/c1-xo-1.json");
        // c1-xo-2 without the onset of Out1, as a shot whose arrival is lost
        $lost = json_decode((string) file_get_contents('tests/fixtures/home-bose/c1-xo-2.json'), true, flags: \JSON_THROW_ON_ERROR);
        $lost['shots'][0]['transfer']['onset'] = null;
        $lost['align'] = null;
        file_put_contents("$dir/c1-xo-2.json", json_encode($lost, \JSON_THROW_ON_ERROR));
        $out = "$dir/out.html";

        try {
            $status = $this->tester()->execute(['dirs' => [$dir], '--out' => $out]);
            $html = (string) file_get_contents($out);
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }

        self::assertSame(Command::SUCCESS, $status);
        $align = explode('<section', explode('id="align"', $html)[1])[0];
        self::assertSame(1, substr_count($align, '<circle'));
        self::assertStringContainsString('c1-xo-2: no clear arrival', $align);
    }

    public function testSessionBUsesStoredSolutionsAndFullBinPredictions(): void
    {
        $out = sys_get_temp_dir().'/sdwa5-dsp-session-b-'.bin2hex(random_bytes(4)).'.html';

        try {
            $status = $this->tester()->execute(['dirs' => ['tests/fixtures/home-bose-b'], '--out' => $out]);
            $html = (string) file_get_contents($out);
        } finally {
            @unlink($out);
        }

        self::assertSame(Command::SUCCESS, $status);
        $align = explode('<section', explode('id="align"', $html)[1])[0];
        self::assertSame(10, substr_count($align, '<circle'));
        self::assertStringContainsString('of the mean +0.6', $align);
        self::assertStringContainsString('of the mean −2.1', $align);
        self::assertStringContainsString('R1 → R2 moved the mean by −2.7 samples (A7).', $align);
        self::assertStringNotContainsString('fill="#d9822b"', $align);

        $verify = explode('<section', explode('id="verify"', $html)[1])[0];
        self::assertSame(3, substr_count($verify, '<svg'));
        self::assertStringContainsString('A4 pass, worst 0.91 dB at 4 kHz', $verify);
        self::assertStringContainsString('A5 fail, worst 1.34 dB at 1.6 kHz', $verify);
        self::assertStringContainsString('A4+A5 pass, worst 0.85 dB at 2 kHz', $verify);
        // two zoom links per panel, and each panel 220 + 220 high
        self::assertSame(6, substr_count($verify, 'stroke-dasharray="4 4"'));
        self::assertSame(3, substr_count($verify, 'height="440"'));
        self::assertStringContainsString('acceptance band', $verify);
    }

    public function testHallTakesWriteTheHallPage(): void
    {
        $out = sys_get_temp_dir().'/sdwa5-dsp-hall-'.bin2hex(random_bytes(4)).'.html';

        try {
            $status = $this->tester()->execute(['dirs' => ['tests/fixtures/hall-2026-12-16'], '--out' => $out]);
            $html = (string) file_get_contents($out);
        } finally {
            @unlink($out);
        }

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('<title>Hall sessions</title>', $html);
        self::assertStringContainsString('<h1>Hall sessions</h1>', $html);
        self::assertStringContainsString('<a href="hall-sessions.html" aria-current="page">Hall sessions</a>', $html);
        self::assertDoesNotMatchRegularExpression('/\b(NAN|INF)\b/', $html);
        // the take log may quote −0.0; the numbers the page computes never show it
        preg_match_all('/<p class="result">(.*?)<\/p>|<li>(?!\d\d:\d\d: )(.*?)<\/li>/s', $html, $computed);
        self::assertStringNotContainsString('−0.0', implode(' ', $computed[0]));
        foreach (['Bench loopbacks', 'Noise floors', 'SKRAM', 'Flexy', 'Box against box', 'Raw against show', 'Tecnares compared: horn way', 'Tecnares compared: low way', 'Tecnares compared: full take', 'Tecnare 1', 'Tecnare 2', 'Tecnare 3 (no horns)', 'All subs, candidate I (subs-cand-i)', 'Whole stack after the wizard (stack-wiz-aligned)', 'Delays', 'Parameter checks', 'Probes against the noise floor', 'Notebook fans'] as $title) {
            self::assertStringContainsString('<summary><h3>'.$title.'</h3>', $html);
        }
        // four chapters, the results first, and every section in one of them
        preg_match_all('~<section class="band (?:chapter|fold)" id="([^"]+)"~', $html, $order);
        $chapters = array_values(array_filter($order[1], static fn (string $id): bool => str_starts_with($id, 'chapter-')));
        self::assertSame(['chapter-results', 'chapter-boxes', 'chapter-sets', 'chapter-checks'], $chapters);
        self::assertSame(['chapter-results', 'stack-parts', 'delays', 'param-checks', 'chapter-boxes', 'skram'], \array_slice($order[1], 0, 6));
        self::assertSame(['chapter-checks', 'bench', 'floors', 'resolution-check', 'probes', 'fans'], \array_slice($order[1], -6));
        // the reading guide stands once, not in every caption
        self::assertSame(1, substr_count($html, 'Lines use variable fractional-octave smoothing'));
        // the table of the sets names each set in words, where the mics stood and the filters
        $sets = explode('<section', explode('id="chapter-sets"', $html)[1])[0];
        self::assertSame(24, substr_count($sets, '<td data-l="Set">'));
        self::assertStringContainsString('<td data-l="Set"><a href="#set-tops-again">Tops, on stands</a></td><td data-l="Played">3 × 20 s pink noise on Out5+Out6 at −20 dB</td><td data-l="Mics">stands P1 to P3</td><td data-l="Filter state">show</td>', $sets);
        // the mics by their spot: on stands, on the floor, side by side
        foreach (['set-tops-again' => ['P1 (M1)', 'P3 (M2)', 'P2 (M3)'], 'set-tops-floor' => ['F1 (M1)', 'F2 (M2)', 'F3 (M3)'], 'set-match' => ['Take 0 (M1)', 'Take 0 (M2)', 'Take 0 (M3)']] as $id => $spots) {
            preg_match_all('~<h4>(.*?)</h4>~', explode('<section', explode('id="'.$id.'"', $html)[1])[0], $panels);
            self::assertSame($spots, $panels[1], $id);
        }
        // every take has a section, so none is left for Other takes
        self::assertStringNotContainsString('id="other"', $html);
        // one SVG per panel: bench 1, floors 3, two boxes 3 each, two differences 3 each, three ways 3 each, three Tecnares 3 each,
        // the 21 sets of repeats of 17./18.12. 3 each, groups and stack 2, delays 8, parameter checks 5, probes 3
        self::assertSame(1 + 3 + 6 + 6 + 9 + 9 + 21 * 3 + 2 + 8 + 5 + 3, substr_count($html, '<svg'));
        // every section folds, closed, with its title and one line under it; the fans section too
        $sections = substr_count($html, '<section class="band fold"');
        self::assertSame(39, $sections);
        self::assertSame($sections, substr_count($html, '<details class="section">'));
        self::assertSame($sections, preg_match_all('~<summary><h3>[^<]+</h3><span class="about">[^<]+</span></summary>~', $html));
        self::assertDoesNotMatchRegularExpression('~<details class="section"[^>]*\bopen~', $html);
        self::assertStringContainsString('<button type="button" data-fold="open">Open all</button><button type="button" data-fold="close">Close all</button>', $html);
        self::assertStringContainsString("addEventListener('hashchange', reveal);", $html);
        // a set of repeats says what it played, from its takes
        self::assertStringContainsString('<span class="about">Played 3 × 20 s pink noise on Out5+Out6 at −20 dB; filters: show.</span>', $html);
        self::assertStringContainsString('<h4 id="stack-parts-groups">', $html);
        self::assertStringContainsString('Trims: 89 at −20 dB, 7 untrimmed (bench), 6 at −30 dB.', $html);
        // the delays section draws the settings table of delays-2026-12-18.json
        $delays = explode('<section', explode('id="delays"', $html)[1])[0];
        self::assertStringContainsString('<table class="stack">', $delays);
        self::assertStringContainsString('<td data-l="Delay">192 samples (4.00 ms) → 302 samples (6.29 ms)</td>', $delays);

        $result = static function (string $id) use ($html): string {
            preg_match('/id="'.$id.'".*?<p class="result">(.*?)<\/p>/s', $html, $match);

            return $match[1] ?? '';
        };
        // the hall sets of 16./17.12. are single takes, and the Tecnare 1 and 3 takes ran with loud notebook fans
        self::assertSame(13, substr_count($html, 'Single takes, no scatter band.'));
        self::assertStringStartsWith('12 of 108 takes ran with the fans faster than 4139 rpm, the fastest of any silence take: tec-1-hf-probe,', $result('fans'));
        self::assertStringContainsString('<li>tec-3-nohorn-hf-probe: fan1 6655–6956, fan2 6933–7187 rpm, faster than any silence take.</li>', $html);
        self::assertStringContainsString('<li>74 takes have no thermal context.</li>', $html);
        self::assertStringNotContainsString('no thermal context.</li><li>', $html);
        self::assertSame('Every output within +0.1 to +0.2 dB of the reference by RMS; no input clips.', $result('bench'));
        // The WAV transfers restore the F2 lines even though the original lag search failed.
        $boxes = explode('<section', explode('id="box-against-box"', $html)[1])[0];
        preg_match_all('~<svg\b.*?</svg>~s', $boxes, $charts);
        self::assertCount(3, $charts[0]);
        foreach ($charts[0] as $chart) {
            self::assertStringContainsString('stroke="#257de0"', $chart);
            self::assertStringContainsString('stroke="#f47230"', $chart);
        }
        self::assertStringContainsString('Flexy 5 − Flexy 10 F1 +0.1 dB, F2 +0.1 dB, F3 −0.1 dB', $result('box-against-box'));
        self::assertStringContainsString('12 of 46 sets exceeded 1.5 dB.', $html);
        self::assertStringContainsString('href="../tools/hall/hires.py"', $html);
        self::assertStringContainsString('Tecnare 3 (no horns) F1 −2.3 dB, F2 −2.1 dB, F3 −2.9 dB', $result('tecnare-hf'));
        self::assertStringContainsString('The box answers in tec-1-hf-probe-4, tec-2-hf-probe, tec-3-nohorn-hf-probe; nothing from it in tec-1-hf-probe, tec-1-hf-probe-2, tec-1-hf-probe-3, tec-1-trace-20.', $result('probes'));

        // the log rows of context.md, also under a take's name before its rename
        $flexy = explode('<section', explode('id="flexy"', $html)[1])[0];
        self::assertStringContainsString('02:01: flexy-1 through OUT4', $flexy);
    }

    public function testShowBaseWritesTheOverviewBesideTheHallPage(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-overview-'.bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            $tester = $this->tester();
            $status = $tester->execute(['dirs' => ['tests/fixtures/hall-2026-12-16'], '--out' => $dir.'/hall-sessions.html', '--show-base' => 'files/presets/2026-12-18-hall-tuned']);
            $html = (string) file_get_contents($dir.'/overview.html');
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('overview.html.', $tester->getDisplay());
        self::assertStringContainsString('<title>Overview</title>', $html);
        self::assertStringContainsString('<a href="overview.html" aria-current="page">Overview</a>', $html);
        self::assertSame(10, substr_count($html, '<section class="band step">'));
        preg_match_all('~<h2>(.*?)</h2>~', $html, $chapters);
        self::assertSame(['Current state', 'Where to find what', 'Tuning steps'], $chapters[1]);
        self::assertStringContainsString('The next event starts from the preset pair <code>2026-12-18-hall-tuned</code>, tuned in the measurement hall on 18 December 2026.', $html);
        // the stack filters, groups alone, sub pair loss, sub/top loss and the stack before and after
        self::assertSame(5, substr_count($html, '<svg'));
        self::assertDoesNotMatchRegularExpression('/\b(NAN|INF)\b/', $html);
        foreach (['stack.html', 'hall-sessions.html#stack-parts-groups', 'hall-sessions.html#delays-pair-loss', 'hall-sessions.html#delays-top-loss', 'hall-sessions.html#stack-parts-wizard'] as $href) {
            self::assertStringContainsString('<a href="'.$href.'">', $html);
        }
        self::assertStringNotContainsString('Its chart is missing', $html);
    }

    public function testShowBaseNeedsTheHall(): void
    {
        $this->expectExceptionMessage('--show-base needs measure takes of the hall.');
        $this->tester()->execute(['dirs' => ['tests/fixtures/home-bose'], '--out' => sys_get_temp_dir().'/sdwa5-dsp-unused.html', '--show-base' => 'files/presets/2026-12-18-hall-tuned']);
    }

    public function testDirectoryWithoutTakesFails(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-empty-'.bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            $this->expectExceptionMessage("No take JSON in $dir");
            $this->tester()->execute(['dirs' => [$dir], '--out' => $dir.'/out.html']);
        } finally {
            rmdir($dir);
        }
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::bootKernel());

        return new CommandTester($application->find('sdwa5-dsp:session-report'));
    }
}
