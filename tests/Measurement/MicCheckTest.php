<?php

namespace App\Tests\Measurement;

use App\Measurement\MicCheck;
use App\Protocol\Scale;
use App\Tests\Support\Signals;
use PHPUnit\Framework\TestCase;

final class MicCheckTest extends TestCase
{
    private string $wav;

    protected function setUp(): void
    {
        $this->wav = sys_get_temp_dir().'/mic-check-'.bin2hex(random_bytes(4)).'.wav';
    }

    protected function tearDown(): void
    {
        @unlink($this->wav);
    }

    /**
     * Two seconds of faint noise with a tap.
     *
     * @return list<float>
     */
    private static function input(float $second, float $peak = 0.1): array
    {
        $samples = array_fill(0, 2 * Scale::SAMPLE_RATE, 0.0001);
        $samples[(int) ($second * Scale::SAMPLE_RATE)] = -$peak;

        return array_values($samples);
    }

    /**
     * @param list<list<float>> $inputs mics 1 and 2 and the reference 3
     *
     * @return list<string|null>
     */
    private function problems(array $inputs): array
    {
        file_put_contents($this->wav, Signals::wav($inputs, 24));

        return array_column(MicCheck::of($this->wav, [1, 2], 3)['inputs'], 'problem');
    }

    public function testMicsTappedInOrderPass(): void
    {
        file_put_contents($this->wav, Signals::wav([self::input(0.5), self::input(1.5), self::input(1.0, 0.0001)], 24));

        $check = MicCheck::of($this->wav, [1, 2], 3);

        self::assertTrue($check['ok']);
        self::assertSame(['input' => 1, 'role' => 'mic', 'peak_db' => -20.0, 'peak_at' => 0.5, 'clipped' => 0, 'problem' => null], $check['inputs'][0]);
        self::assertSame('reference', $check['inputs'][2]['role']);
        self::assertSame('passed', MicCheck::text($check));
    }

    public function testEveryFaultIsNamedAtItsInput(): void
    {
        $quiet = self::input(1.0, 0.0001);
        $silent = array_fill(0, 2 * Scale::SAMPLE_RATE, 0.0);

        [$first, $second] = $this->problems([self::input(1.5), self::input(0.5), $quiet]);
        self::assertNull($first);
        self::assertStringContainsString('not after the one of IN1', (string) $second);
        self::assertStringContainsString('Digital silence', (string) $this->problems([$silent, self::input(1.5), $quiet])[0]);
        self::assertStringContainsString('No tap', (string) $this->problems([self::input(0.5), self::input(1.5, 0.001), $quiet])[1]);
        self::assertStringContainsString('clipped 1 samples', (string) $this->problems([self::input(0.5), self::input(1.5, 1.0), $quiet])[1]);
        self::assertStringContainsString('hum', (string) $this->problems([self::input(0.5), self::input(1.5), self::input(1.0, 0.01)])[2]);

        self::assertStringStartsWith('IN3: The loopback is not silent.', MicCheck::text(MicCheck::of($this->wav, [1, 2], 3)));
    }
}
