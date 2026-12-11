<?php

namespace App\Tests\Transport;

use App\Command\UdevNamesCommand;
use App\Transport\HidrawLocator;
use App\Transport\UdevNames;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class UdevNamesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/udev-names-'.bin2hex(random_bytes(4));
        foreach (['hidraw0' => '0003:00000168:00000821', 'hidraw1' => '0003:0000046D:0000C52B', 'hidraw2' => '0003:00000168:00000821'] as $node => $id) {
            (new Filesystem())->dumpFile(\sprintf('%s/sys/%s/device/uevent', $this->root, $node), "DRIVER=hid-generic\nHID_ID={$id}\n");
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testRulesNameEachPortOnce(): void
    {
        $rules = UdevNames::rules(['rack1' => 'platform-xhci-hcd.0.auto-usb-0:1:1.0', 'rack2' => 'platform-xhci-hcd.0.auto-usb-0:2:1.0']);

        self::assertStringContainsString('SUBSYSTEM=="hidraw", ATTRS{idVendor}=="0168", ATTRS{idProduct}=="0821", IMPORT{builtin}="path_id"', $rules);
        self::assertStringContainsString('ENV{ID_PATH}=="platform-xhci-hcd.0.auto-usb-0:2:1.0", SYMLINK+="sdwa5-dsp-rack2"', $rules);
        self::assertSame(2, substr_count($rules, 'SYMLINK+='));
    }

    public function testRulesRefuseBadNamesAndTwoNamesForOnePort(): void
    {
        foreach ([['Rack 1' => 'pci-0000:00:14.0-usb-0:1:1.0'], ['r1' => 'a" , RUN+="x'], ['r1' => 'p', 'r2' => 'p'], []] as $names) {
            try {
                UdevNames::rules($names);
                self::fail('Refused: '.json_encode($names));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testIdPathFromUdevadmProperties(): void
    {
        self::assertSame('pci-0000:00:14.0-usb-0:3:1.0', UdevNames::idPath("DEVNAME=/dev/hidraw0\nID_PATH=pci-0000:00:14.0-usb-0:3:1.0\nID_PATH_TAG=pci-0000_00_14_0-usb-0_3_1_0\n"));
        self::assertNull(UdevNames::idPath("DEVNAME=/dev/hidraw0\n"));
    }

    public function testCommandListsUnitsAndWritesTheRuleFromNodes(): void
    {
        $paths = [$this->root.'/dev/hidraw0' => 'usb-port-a', $this->root.'/dev/hidraw2' => 'usb-port-b'];
        $command = new UdevNamesCommand(
            new HidrawLocator($this->root.'/sys', $this->root.'/dev'),
            static fn (string $node): string => isset($paths[$node]) ? "ID_PATH={$paths[$node]}\n" : '',
        );
        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertMatchesRegularExpression('#hidraw0\s+usb-port-a#', $tester->getDisplay());
        self::assertStringNotContainsString('hidraw1', $tester->getDisplay(), 'a mouse is no 8x8');

        $file = $this->root.'/'.UdevNames::FILE;
        self::assertSame(Command::SUCCESS, $tester->execute(['names' => ['rack1='.$this->root.'/dev/hidraw2', 'rack2=usb-port-a'], '--write' => $file]));
        self::assertStringContainsString('ENV{ID_PATH}=="usb-port-b", SYMLINK+="sdwa5-dsp-rack1"', (string) file_get_contents($file));

        self::assertSame(Command::FAILURE, $tester->execute(['names' => ['rack1='.$this->root.'/dev/hidraw1']]));
        self::assertStringContainsString('has no ID_PATH', $tester->getDisplay());
    }
}
