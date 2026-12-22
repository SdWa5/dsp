<?php

namespace App\Tests\Command;

use App\Bridge\BridgeClient;
use App\Command\TuneCommand;
use App\Tests\Support\BridgeProcess;
use App\Tests\Support\FakeDuplex;
use App\Tests\Support\TuningBase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * sdwa5-dsp:tune against a bridge subprocess on the simulated device, with FakeDuplex as the room.
 */
final class TuneCommandTest extends KernelTestCase
{
    private BridgeProcess $bridge;
    private BridgeClient $client;
    private string $directory;

    protected function setUp(): void
    {
        FakeDuplex::reset();
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-tune-'.bin2hex(random_bytes(4));
        $this->bridge = new BridgeProcess();
        $this->client = new BridgeClient($this->bridge->socket);
        TuningBase::apply($this->client);
    }

    protected function tearDown(): void
    {
        $this->bridge->stop();
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $input
     */
    private function tune(array $input): CommandTester
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('sdwa5-dsp:tune'));
        $tester->execute($input + ['--socket' => $this->bridge->socket, '--dir' => $this->directory], ['interactive' => false]);

        return $tester;
    }

    public function testDeviceRigReferenceDefaultsToOut7(): void
    {
        $command = (new Application(self::bootKernel()))->find('sdwa5-dsp:tune');
        self::assertSame('out7', $command->getDefinition()->getOption('reference-output')->getDefault());
    }

    public function testTakePrintsTheShotsAndSavesTheJson(): void
    {
        $tester = $this->tune(['action' => 'take', 'args' => ['out1', 'out2'], '--save' => 'pair']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        self::assertStringContainsString('Out1', $display);
        self::assertMatchesRegularExpression('/Out2\s+\+0\.26\d ms, \+12\.\d\d samples/', $display);
        self::assertStringContainsString('1kHz', $display);
        self::assertFileExists($this->directory.'/pair.json');
    }

    public function testTakeWithSeveralMicsPrintsEveryMic(): void
    {
        $tester = $this->tune(['action' => 'take', 'args' => ['out1', 'out2'], '--save' => 'three', '--mic-channel' => '1, 2,3']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        self::assertStringContainsString('Mic on input 1:', $display);
        self::assertStringContainsString('Mic on input 3:', $display);
        $json = json_decode((string) file_get_contents($this->directory.'/three.json'), true);
        self::assertIsArray($json);
        self::assertSame([1, 2, 3], $json['mic_inputs']);
        self::assertSame([1, 2, 3], $json['mic_channels']);
    }

    public function testTakeNamesTheCalibrationOfEveryMicAndRefusesAnUnrecordedInput(): void
    {
        mkdir($this->directory);
        $cal = $this->directory.'/in2.txt';
        file_put_contents($cal, "100 2.0\n10000 2.0\n");

        $tester = $this->tune(['action' => 'take', 'args' => ['out1', 'out2'], '--save' => 'cal', '--mic-channel' => '1,2', '--cal' => ['2:'.$cal]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $json = json_decode((string) file_get_contents($this->directory.'/cal.json'), true);
        self::assertIsArray($json);
        self::assertSame([2 => realpath($cal)], $json['cal']);
        self::assertSame([1], array_keys($json['calibrations']));

        $refused = $this->tune(['action' => 'take', 'args' => ['out1', 'out2'], '--save' => 'cal3', '--mic-channel' => '1,2', '--cal' => ['3:'.$cal]]);

        self::assertNotSame(Command::SUCCESS, $refused->getStatusCode());
        self::assertStringContainsString('--cal names channel 3, which is not recorded.', $refused->getDisplay());
    }

    public function testContextRefusesAMissingJournalAndKeepsTheContexts(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory.'/a.context.json', '{"thermal": [1]}');
        $tester = $this->tune(['action' => 'context', '--thermal' => $this->directory.'/missing.log']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Cannot read the thermal journal', $tester->getDisplay());
        self::assertSame('{"thermal": [1]}', file_get_contents($this->directory.'/a.context.json'));
    }

    public function testTakeRefusesABadLeadBeforeAnyTake(): void
    {
        $tester = $this->tune(['action' => 'take', 'args' => ['out1'], '--lead' => '-5']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The lead takes 0 to 600 seconds', $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->directory);
    }

    public function testTakeCountsDownOnThePaFirstAndPutsTheDeviceBack(): void
    {
        $before = $this->client->request('state');

        $tester = $this->tune(['action' => 'take', 'args' => ['out1'], '--save' => 'counted', '--lead' => '1', '--chime-outputs' => 'out2', '--chime-trim' => '-40', '--end-chime' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        self::assertLessThan(strpos($display, 'Saved'), strpos($display, 'Countdown of 1 s on the PA'));
        self::assertGreaterThan(strpos($display, 'Saved'), strpos($display, 'End chimes on the PA'));
        self::assertFileExists($this->directory.'/counted.json');
        self::assertSame($before, $this->client->request('state'));
    }

    public function testSetWritesThroughTheHistoryOp(): void
    {
        $tester = $this->tune(['action' => 'set', 'args' => ['outputs.1.phase=true', 'outputs.1.delay=5', 'outputs.1.delay=12']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $state = $this->client->request('state');
        self::assertIsArray($state);
        self::assertTrue($state['outputs'][1]['phase']);
        self::assertSame(12, $state['outputs'][1]['delay']);
        self::assertStringContainsString('outputs.1.delay', $tester->getDisplay());
    }

    public function testSetRefusesAnUnknownPath(): void
    {
        $tester = $this->tune(['action' => 'set', 'args' => ['outputs.1.nothing=1']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Unknown setting', $tester->getDisplay());
    }

    public function testSetRefusesValuesOutOfTheDeviceRange(): void
    {
        foreach (['outputs.0.lpf.slope=24' => 'Slope must be 0..20', 'outputs.0.lpf.freq=2000' => 'Frequency index must be 0..300', 'outputs.0.peq.0.type=9' => 'PEQ type must be 0..6', 'outputs.0.delay=40000' => 'Delay must be 0..32640'] as $arg => $message) {
            $tester = $this->tune(['action' => 'set', 'args' => [$arg]]);

            self::assertSame(Command::FAILURE, $tester->getStatusCode(), $arg);
            self::assertStringContainsString($message, $tester->getDisplay(), $arg);
        }
        $state = $this->client->request('state');
        self::assertIsArray($state);
        self::assertSame(0, $state['outputs'][0]['lpf']['slope']);
        self::assertSame(0, $state['outputs'][0]['delay']);
    }

    public function testRevertRestoresValuesWrittenWithSet(): void
    {
        self::assertSame(Command::SUCCESS, $this->tune(['action' => 'start', '--group' => ['low:out1', 'high:out2']])->getStatusCode());
        $this->tune(['action' => 'set', 'args' => ['outputs.0.lpf.freq=170', 'outputs.0.lpf.slope=10']]);

        $revert = $this->tune(['action' => 'revert']);

        self::assertSame(Command::SUCCESS, $revert->getStatusCode(), $revert->getDisplay());
        $state = $this->client->request('state');
        self::assertIsArray($state);
        self::assertSame(0, $state['outputs'][0]['lpf']['slope']);
        self::assertStringContainsString('outputs.0.lpf.slope', $revert->getDisplay());
    }

    public function testKeepEndsTheSessionAndNamesTheBackup(): void
    {
        self::assertSame(Command::FAILURE, $this->tune(['action' => 'keep'])->getStatusCode());
        $this->tune(['action' => 'start', '--group' => ['low:out1', 'high:out2']]);
        $this->tune(['action' => 'set', 'args' => ['outputs.0.gain=270']]);

        $keep = $this->tune(['action' => 'keep']);

        self::assertSame(Command::SUCCESS, $keep->getStatusCode(), $keep->getDisplay());
        self::assertStringContainsString('backup-', $keep->getDisplay());
        self::assertStringContainsString('No tuning session', $this->tune(['action' => 'status'])->getDisplay());
        $state = $this->client->request('state');
        self::assertIsArray($state);
        self::assertSame(270, $state['outputs'][0]['gain']);
    }

    public function testEditChangesAProposal(): void
    {
        FakeDuplex::$delays = [1 => 140.0, 2 => 140.0];
        self::assertSame(Command::SUCCESS, $this->tune(['action' => 'start', '--group' => ['low:out1', 'high:out2']])->getStatusCode());
        $this->tune(['action' => 'set', 'args' => ['outputs.0.lpf.freq=170', 'outputs.0.lpf.slope=10', 'outputs.1.hpf.freq=170', 'outputs.1.hpf.slope=10', 'outputs.1.delay=12']]);
        self::assertSame(Command::SUCCESS, $this->tune(['action' => 'align', 'args' => ['low', 'high']])->getStatusCode());

        $edit = $this->tune(['action' => 'edit', 'args' => ['align', 'outputs.1.delay=6']]);
        self::assertSame(Command::SUCCESS, $edit->getStatusCode(), $edit->getDisplay());
        self::assertMatchesRegularExpression('/outputs\.1\.delay\s+12\s+6/', $edit->getDisplay());
        self::assertStringContainsString('Edited by hand', $edit->getDisplay());

        $wrong = $this->tune(['action' => 'edit', 'args' => ['align', 'outputs.9.delay=1']]);
        self::assertSame(Command::FAILURE, $wrong->getStatusCode());
        self::assertStringContainsString('not part of the proposal', $wrong->getDisplay());

        self::assertMatchesRegularExpression('/outputs\.1\.delay\s+12\s+0/', $this->tune(['action' => 'edit', 'args' => ['align']])->getDisplay());
    }

    public function testVerdictNamesTheWorstBand(): void
    {
        $bands = [['label' => '1kHz', 'hz' => 1000.0, 'deviation' => -0.2], ['label' => '1.6kHz', 'hz' => 1600.0, 'deviation' => 1.4]];

        self::assertSame('Fail at 1.6kHz: 1.40 dB off, limit 1 dB.', TuneCommand::verdict(['pass' => false, 'worst' => '1.6kHz', 'limit' => 1.0, 'bands' => $bands]));
        self::assertSame('Pass: every third-octave band within 1 dB of the prediction (worst 0.20 dB at 1kHz).', TuneCommand::verdict(['pass' => true, 'worst' => '1kHz', 'limit' => 1.0, 'bands' => $bands]));
        self::assertNull(TuneCommand::verdict(['pass' => null, 'worst' => null, 'limit' => 1.0, 'bands' => []]));
    }

    public function testAlignRunsRepeatTheTake(): void
    {
        FakeDuplex::$delays = [1 => 140.0, 2 => 140.0];
        $this->tune(['action' => 'start', '--group' => ['low:out1', 'high:out2']]);
        $this->tune(['action' => 'set', 'args' => ['outputs.0.lpf.freq=170', 'outputs.0.lpf.slope=10', 'outputs.1.hpf.freq=170', 'outputs.1.hpf.slope=10', 'outputs.1.delay=12']]);

        $align = $this->tune(['action' => 'align', 'args' => ['low', 'high'], '--runs' => '3']);
        self::assertSame(Command::SUCCESS, $align->getStatusCode(), $align->getDisplay());
        self::assertMatchesRegularExpression('/ 3 runs, a further run within ± \d+\.\d samples \(95 % prediction, gate ± 3\)\./u', $align->getDisplay());
        self::assertStringNotContainsString('does not repeat', $align->getDisplay());

        $refused = $this->tune(['action' => 'align', 'args' => ['low', 'high'], '--runs' => 'two']);
        self::assertSame(Command::FAILURE, $refused->getStatusCode());
        self::assertStringContainsString('--runs must be a whole number.', $refused->getDisplay());

        $given = $this->tune(['action' => 'align', 'args' => ['low', 'high'], '--from' => '500', '--to' => '2000']);
        self::assertSame(Command::SUCCESS, $given->getStatusCode(), $given->getDisplay());
        self::assertStringContainsString('Given region 500 to 2000 Hz, centre 1000 Hz.', $given->getDisplay());
        foreach ([['--from' => 'x', '--to' => '2000'], ['--from' => '500']] as $options) {
            $refused = $this->tune(['action' => 'phase', 'args' => ['low', 'high']] + $options);
            self::assertSame(Command::FAILURE, $refused->getStatusCode(), $refused->getDisplay());
        }
    }

    public function testSessionActionsAlignApplyAndRevert(): void
    {
        FakeDuplex::$delays = [1 => 140.0, 2 => 140.0];
        self::assertSame(Command::SUCCESS, $this->tune(['action' => 'start', '--group' => ['low:out1', 'high:out2']])->getStatusCode());
        $this->tune(['action' => 'set', 'args' => ['outputs.0.lpf.freq=170', 'outputs.0.lpf.slope=10', 'outputs.1.hpf.freq=170', 'outputs.1.hpf.slope=10', 'outputs.1.delay=12']]);

        $align = $this->tune(['action' => 'align', 'args' => ['low', 'high']]);
        self::assertSame(Command::SUCCESS, $align->getStatusCode(), $align->getDisplay());
        self::assertMatchesRegularExpression('/outputs\.1\.delay\s+12\s+0/', $align->getDisplay());

        $apply = $this->tune(['action' => 'apply', 'args' => ['align'], '--yes' => true]);
        self::assertSame(Command::SUCCESS, $apply->getStatusCode(), $apply->getDisplay());
        self::assertStringContainsString('"touched": [', $this->tune(['action' => 'status'])->getDisplay());

        $verify = $this->tune(['action' => 'verify', 'args' => ['align']]);
        self::assertSame(Command::SUCCESS, $verify->getStatusCode(), $verify->getDisplay());
        self::assertStringContainsString('Pass: every third-octave band within 1 dB of the prediction', $verify->getDisplay());

        self::assertSame(Command::FAILURE, $this->tune(['action' => 'discard'])->getStatusCode());
        // The proposal set the delay back to 0, the backup value, so revert has nothing left to write
        self::assertSame(Command::SUCCESS, $this->tune(['action' => 'revert'])->getStatusCode());
        self::assertStringContainsString('"touched": []', $this->tune(['action' => 'status'])->getDisplay());
        self::assertSame(Command::SUCCESS, $this->tune(['action' => 'discard'])->getStatusCode());
        self::assertStringContainsString('No tuning session', $this->tune(['action' => 'status'])->getDisplay());
    }
}
