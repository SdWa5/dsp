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
        foreach (['A2 repeatability', 'A3 planted cut', 'Arrivals', 'Align per take', 'Mic channels'] as $title) {
            self::assertStringContainsString($title, $html);
        }
        self::assertStringContainsString('Every take played periodic pink noise', $html);
        // decided statistics names
        foreach (['±1 SD band', '± √2 · s band', 'acceptance band', 'random error band of γ²', 'evaluated range'] as $name) {
            self::assertStringContainsString($name, $html);
        }
        // A2, A3 and Mic channels draw their zoom chart inside the same SVG
        self::assertSame(6, substr_count($html, '<svg'));
        self::assertDoesNotMatchRegularExpression('/\b(NAN|INF)\b/', $html);

        $align = explode('id="align"', $html)[1];
        $align = explode('<section', $align)[0];
        // c1-xo-1 and c1-xo-2 solve; c1-xo-3 lost the arrival of Out1 and is listed
        self::assertSame(2, substr_count($align, '<circle'));
        self::assertStringContainsString('c1-xo-3: no clear arrival', $align);

        $arrivals = explode('<section', explode('id="arrivals"', $html)[1])[0];
        // a2-full-1 to 5 and c1-xo-1 to 2, by onset and by peak
        self::assertSame(14, substr_count($arrivals, '<circle'));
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
