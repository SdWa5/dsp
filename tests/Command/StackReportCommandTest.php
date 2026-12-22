<?php

declare(strict_types=1);

namespace App\Tests\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class StackReportCommandTest extends KernelTestCase
{
    private const PRESET = 'files/presets/2026-12-17-optimal-order';
    private const HALL = 'files/presets/2026-12-18-hall-tuned';

    /** The page names its pair, gives each section a band of its own and folds the stages. */
    public function testReport(): void
    {
        $html = $this->report(self::PRESET);

        // the page title is the tab's label, the pair is named below it
        self::assertStringContainsString('<title>Settings</title>', $html);
        self::assertStringContainsString('<h1>Settings</h1>', $html);
        self::assertStringContainsString('<p>The settings of <code>2026-12-17-optimal-order.bin</code> and <code>2026-12-17-optimal-order.dcx.json</code>. All stored states', $html);
        // no review and no second pair, so neither section
        self::assertSame(
            ['Settings at a glance', 'Magnitude with gains', 'Phase without pure delay', 'Settings by stage'],
            $this->sections($html),
        );
        self::assertSame(2, preg_match_all('~<svg\b.*?</svg>~s', $html, $charts));
        foreach ($charts[0] as $chart) {
            self::assertSame(4, preg_match_all('~<path\b[^>]*stroke-width="2"~s', $chart));
        }
        self::assertSame(1 + 6, substr_count($html, '<table class="stack">'));
        self::assertSame(6, substr_count(explode('<details class="method">', $html)[1] ?? '', '<table class="stack">'));

        self::assertSame(2, preg_match_all('~<figcaption>(.*?)</figcaption>~s', $html, $captions));
        self::assertStringContainsString('no box, driver, room or limiter', $captions[1][0]);
        self::assertStringContainsString('No sums:', $captions[1][0]);
        self::assertStringContainsString('<a href="hall-sessions.html">', $captions[1][0]);
        self::assertStringContainsString('pure delay', $captions[1][1]);
    }

    /** The start of the next event says so, and --changes adds what a second pair sets differently. */
    public function testChanges(): void
    {
        $html = $this->report(self::HALL, ['--changes' => 'files/presets/2026-12-19-krampustek']);

        self::assertStringContainsString('The next event starts from <code>2026-12-18-hall-tuned</code>', $html);
        self::assertSame(
            ['Settings at a glance', 'Changes at Krampustek', 'Magnitude with gains', 'Phase without pure delay', 'Parameter certainty', 'Settings by stage'],
            $this->sections($html),
        );
        self::assertStringContainsString('<td data-l="Group">Tops, low way</td><td data-l="Setting">Gain</td><td data-l="2026-12-18-hall-tuned">0 dB</td><td data-l="2026-12-19-krampustek">3 dB</td>', $html);
        self::assertStringNotContainsString('source Sum not modelled', $html);
    }

    /** A second pair without its files fails like a missing dump. */
    public function testMissingChanges(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['dump' => self::HALL.'.bin', 'dcx' => self::HALL.'.dcx.json', '--changes' => 'files/presets/missing']));
        self::assertStringContainsString('files/presets/missing.bin', $tester->getDisplay());
    }

    /** The show base's review renders as the certainty table, the certainty in words. */
    public function testCertaintyTable(): void
    {
        $html = $this->report(self::HALL);

        self::assertStringContainsString('<h2>Parameter certainty</h2>', $html);
        $table = explode('</table>', explode('<table class="stack certainty">', $html)[1] ?? '')[0];
        self::assertSame(12, substr_count($table, '<td data-l="Parameter">'));
        self::assertSame(['high' => 6, 'medium' => 4, 'low' => 2], [
            'high' => substr_count($table, '<td data-l="Certainty">high</td>'),
            'medium' => substr_count($table, '<td data-l="Certainty">medium</td>'),
            'low' => substr_count($table, '<td data-l="Certainty">low</td>'),
        ]);
        self::assertStringContainsString('<td data-l="Parameter">Flexy high-pass</td><td data-l="Value">35.1 Hz LR24</td><td data-l="Set by">owner</td>', $table);
    }

    /** A missing dump fails with the file path. */
    public function testMissingDump(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['dump' => 'missing-stack-dump.bin']));
        self::assertStringContainsString('missing-stack-dump.bin', $tester->getDisplay());
    }

    /** Invalid feeds name the entire feed entry. */
    public function testInvalidFeed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('out5:Z');

        $this->tester()->execute(['dump' => self::PRESET.'.bin', 'dcx' => self::PRESET.'.dcx.json', '--feed' => 'out5:Z']);
    }

    private function tester(): CommandTester
    {
        return new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:stack-report'));
    }

    /**
     * @param array<string, string> $options
     */
    private function report(string $preset, array $options = []): string
    {
        $out = tempnam(sys_get_temp_dir(), 'stack-report-');
        self::assertNotFalse($out);

        try {
            self::assertSame(Command::SUCCESS, $this->tester()->execute(['dump' => $preset.'.bin', 'dcx' => $preset.'.dcx.json', '--out' => $out, ...$options]));

            return (string) file_get_contents($out);
        } finally {
            unlink($out);
        }
    }

    /**
     * @return list<string> the h2 in page order
     */
    private function sections(string $html): array
    {
        preg_match_all('~<h2>(.*?)</h2>~s', $html, $matches);

        return array_map(trim(...), $matches[1]);
    }
}
