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
    private const CAPTION = "Electrical response of the DSP settings only: no box, driver, room or limiter. Phase without each path's pure delay; the delays are in the table. No sums: the delays and the Flexy polarity line the boxes up acoustically, so an electrical sum would show notches the room does not hear. The measured stack is on the Hall sessions page.";

    /** Both charts show all paths and share the settings and caption. */
    public function testReport(): void
    {
        $out = tempnam(sys_get_temp_dir(), 'stack-report-');
        self::assertNotFalse($out);

        try {
            $status = $this->tester()->execute(['dump' => self::PRESET.'.bin', 'dcx' => self::PRESET.'.dcx.json', '--out' => $out]);
            $html = (string) file_get_contents($out);
        } finally {
            unlink($out);
        }

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(2, preg_match_all('~<svg\b.*?</svg>~s', $html, $charts));
        foreach ($charts[0] as $chart) {
            self::assertSame(6, preg_match_all('~<path\b[^>]*stroke-width="2"~s', $chart));
        }
        self::assertStringContainsString('<table class="stack">', $html);
        self::assertSame(substr_count($html, '<table class="stack">'), substr_count($html, '<colgroup><col style="width:15%">'));
        self::assertSame(self::CAPTION, html_entity_decode(strip_tags($this->caption($html)), ENT_QUOTES, 'UTF-8'));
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

    private function caption(string $html): string
    {
        preg_match('~<figcaption>(.*?)</figcaption>~s', $html, $match);

        return $match[1] ?? '';
    }
}
