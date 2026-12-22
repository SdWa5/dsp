<?php

namespace App\Tests\Command;

use App\Protocol\Scale;
use App\Tests\Support\Signals;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * sdwa5-dsp:mic-match on takes of sdwa5-dsp:measure --wav: the files it writes bring the further mics onto the
 * reference mic when sdwa5-dsp:measure applies them with --cal.
 */
final class MicMatchCommandTest extends KernelTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-mic-match-'.bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $input
     */
    private function console(string $command, array $input): CommandTester
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find($command));
        $tester->execute($input, ['interactive' => false]);

        return $tester;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<mixed>
     */
    private function measure(string $wav, string $save, array $input = []): array
    {
        $this->console('sdwa5-dsp:measure', $input + ['-c' => '1,2,3', '--wav' => $wav, '--relative' => '1', '--save' => $save, '--dir' => $this->directory])->assertCommandIsSuccessful();
        $json = json_decode((string) file_get_contents($this->directory.'/'.$save.'.json'), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        return $json;
    }

    /**
     * Band levels of one channel of a take.
     *
     * @param array<mixed> $take
     *
     * @return list<float>
     */
    private static function bands(array $take, int $channel): array
    {
        self::assertIsArray($take['channels'][$channel]['bands'] ?? null);

        return array_values(array_map(static fn (array $band): float => (float) $band['db'], $take['channels'][$channel]['bands']));
    }

    public function testTheFilesBringTheFurtherMicsOntoTheFirst(): void
    {
        $noise = Signals::pinkNoise(2 * Scale::SAMPLE_RATE);
        // Mic 2 reads 2 dB above mic 1 in every band, mic 3 1.5 dB below.
        $wav = $this->directory.'/match.wav';
        file_put_contents($wav, Signals::wav([
            $noise,
            array_map(static fn (float $x): float => $x * 10 ** (2 / 20), $noise),
            array_map(static fn (float $x): float => $x * 10 ** (-1.5 / 20), $noise),
        ], 24));
        $this->measure($wav, 'match');
        $calibration = $this->directory.'/calibration';

        $tester = $this->console('sdwa5-dsp:mic-match', ['take' => $this->directory.'/match.json', '--dir' => $calibration]);

        $tester->assertCommandIsSuccessful();
        $text = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Mics brought onto input 1:', $text);
        self::assertMatchesRegularExpression('/2 \S+\/match-in2\.txt 31 none \+2\.00 dB at \S+/', $text);
        self::assertMatchesRegularExpression('/3 \S+\/match-in3\.txt 31 none -1\.50 dB at \S+/', $text);
        $in2 = $calibration.'/match-in2.txt';
        $in3 = $calibration.'/match-in3.txt';
        self::assertStringContainsString(\sprintf('For later takes: --cal=2:%s --cal=3:%s', $in2, $in3), $text);
        self::assertStringStartsWith("* sdwa5-dsp:mic-match: input 2 onto input 1, from {$this->directory}/match.json\n", (string) file_get_contents($in2));

        // A second run keeps the files, because takes name them.
        $again = $this->console('sdwa5-dsp:mic-match', ['take' => $this->directory.'/match.json', '--dir' => $calibration]);
        self::assertSame(Command::INVALID, $again->getStatusCode());
        self::assertStringContainsString('never overwritten', (string) preg_replace('/\s+/', ' ', $again->getDisplay()));
        self::assertSame(0o444, fileperms($in2) & 0o777);

        // Applied, the files leave no difference to mic 1 in any band.
        $check = $this->measure($wav, 'check', ['--cal' => ['2:'.$in2, '3:'.$in3]]);
        $mic1 = self::bands($check, 1);
        foreach ([2, 3] as $channel) {
            foreach (self::bands($check, $channel) as $i => $db) {
                self::assertEqualsWithDelta($mic1[$i], $db, 0.02, \sprintf('input %d band %d', $channel, $i));
            }
        }
    }

    public function testTheTakeDecidesTheReferenceAndAProblemFails(): void
    {
        $noise = Signals::pinkNoise(2 * Scale::SAMPLE_RATE);
        $wav = $this->directory.'/silent.wav';
        file_put_contents($wav, Signals::wav([$noise, $noise, array_fill(0, 2 * Scale::SAMPLE_RATE, 0.0)], 24));
        $this->measure($wav, 'silent', ['--relative' => '2']);

        $tester = $this->console('sdwa5-dsp:mic-match', ['take' => $this->directory.'/silent.json', '--dir' => $this->directory]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $text = (string) preg_replace(['/^ ! /m', '/\s+/'], ['', ' '], $tester->getDisplay());
        self::assertStringContainsString('Mics brought onto input 2:', $text);
        self::assertStringContainsString('3 none – – –', $text);
        self::assertStringContainsString('Input 3 has fewer than two usable bands.', $text);
        self::assertFileExists($this->directory.'/silent-in1.txt');
        self::assertFileDoesNotExist($this->directory.'/silent-in3.txt');

        $invalid = [
            '--relative must be an input number, not "x".' => ['--relative' => 'x'],
            'Input 4 is not in the take, which holds 1,2,3.' => ['--relative' => '4'],
            'Cannot read the take' => ['take' => $this->directory.'/none.json'],
        ];
        foreach ($invalid as $message => $input) {
            $tester = $this->console('sdwa5-dsp:mic-match', $input + ['take' => $this->directory.'/silent.json', '--dir' => $this->directory]);
            self::assertSame(Command::INVALID, $tester->getStatusCode(), $message);
            self::assertStringContainsString($message, (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        }
    }
}
