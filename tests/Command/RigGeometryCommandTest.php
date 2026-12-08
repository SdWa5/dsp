<?php

namespace App\Tests\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * sdwa5-dsp:rig-geometry on the home rig fixture and on a copy with a contradicting reading.
 */
final class RigGeometryCommandTest extends KernelTestCase
{
    public function testHomeRigPrintsDerivedValuesAndPasses(): void
    {
        $tester = $this->tester();

        $status = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('128.6', $tester->getDisplay());
        self::assertStringContainsString('mic.to_woofer.out1', $tester->getDisplay());
        // every reading is in since the mic readings of 2026-12-08
        self::assertStringNotContainsString('Missing readings', $tester->getDisplay());
        self::assertStringContainsString('Out1 arrives later than Out2', $tester->getDisplay());
    }

    public function testContradictingReadingFails(): void
    {
        $fixture = \dirname(__DIR__).'/fixtures/home-bose/geometry.json';
        $data = json_decode((string) file_get_contents($fixture), true, flags: \JSON_THROW_ON_ERROR);
        $data['measured']['table.depth']['value'] = 76.7;
        $file = sys_get_temp_dir().'/sdwa5-dsp-geometry-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($file, json_encode($data, \JSON_THROW_ON_ERROR));

        try {
            $tester = $this->tester();
            $status = $tester->execute(['file' => $file, '--json' => true]);
        } finally {
            unlink($file);
        }

        self::assertSame(Command::FAILURE, $status);
        $result = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertFalse($result['checks'][0]['ok']);
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::bootKernel());

        return new CommandTester($application->find('sdwa5-dsp:rig-geometry'));
    }
}
