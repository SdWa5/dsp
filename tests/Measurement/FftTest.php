<?php

namespace App\Tests\Measurement;

use App\Measurement\Fft;
use App\Measurement\Fftw;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The PHP FFT against a direct DFT, and the FFTW path (Fftw) against the PHP FFT. The FFTW tests are skipped where
 * FFI or libfftw3 is missing.
 */
final class FftTest extends TestCase
{
    /** Relative to the largest bin; both paths round differently, the PHP FFT and FFTW differ by ca. 1e-13 */
    private const TOLERANCE = 1e-10;

    public function testThePhpFftMatchesADirectDft(): void
    {
        $samples = self::noise(16, 1);
        [$re, $im] = (new Fft(16, false))->transform($samples);
        [$dftRe, $dftIm] = self::dft($samples, null, -1);

        self::assertClose($dftRe, $re);
        self::assertClose($dftIm, $im);
    }

    public function testThePhpInverseGivesTheSignalBack(): void
    {
        $real = self::noise(64, 2);
        $imag = self::noise(64, 3);
        $fft = new Fft(64, false);
        [$re, $im] = $fft->transform($real, $imag);
        [$backRe, $backIm] = $fft->inverse($re, $im);

        self::assertClose($real, $backRe);
        self::assertClose($imag, $backIm);
    }

    public function testFalseKeepsToThePhpFft(): void
    {
        self::assertFalse((new Fft(8, false))->usesFftw());
        self::assertSame(Fftw::available(), (new Fft(8))->usesFftw());
    }

    public function testZeroInTheEnvironmentKeepsEveryFftInPhp(): void
    {
        $script = \sprintf('require %s; echo var_export((new %s(8))->usesFftw(), true);', var_export(\dirname(__DIR__, 2).'/vendor/autoload.php', true), Fft::class);
        $off = new Process([\PHP_BINARY, '-r', $script], env: ['SDWA5_DSP_FFTW' => '0']);
        $off->mustRun();
        self::assertSame('false', $off->getOutput());

        $on = new Process([\PHP_BINARY, '-r', $script], env: ['SDWA5_DSP_FFTW' => '1']);
        $on->mustRun();
        self::assertSame(var_export(Fftw::available(), true), $on->getOutput());
    }

    public function testTheLengthIsCheckedOnBothPaths(): void
    {
        foreach ([true, false] as $native) {
            try {
                (new Fft(8, $native))->power([1.0, 2.0]);
                self::fail('No LengthException');
            } catch (\LengthException $e) {
                self::assertSame('The FFT needs 8 samples, got 2.', $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function sizes(): iterable
    {
        yield '2' => [2];
        yield '8' => [8];
        yield '1024' => [1024];
        yield '65536' => [65536];
    }

    #[DataProvider('sizes')]
    public function testFftwMatchesThePhpFft(int $size): void
    {
        if (!Fftw::available()) {
            self::markTestSkipped('FFTW does not load here (FFI, ffi.enable or libfftw3).');
        }
        $native = new Fft($size);
        $php = new Fft($size, false);
        self::assertTrue($native->usesFftw());
        $real = self::noise($size, 4);
        $imag = self::noise($size, 5);

        self::assertClose($php->power($real), $native->power($real));
        self::assertPairClose($php->transform($real), $native->transform($real));
        self::assertPairClose($php->transform($real, $imag), $native->transform($real, $imag));
        [$re, $im] = $php->transform($real, $imag);
        self::assertPairClose($php->inverse($re, $im), $native->inverse($re, $im));
        self::assertCount($size, $native->transform($real)[0]);
        self::assertCount(intdiv($size, 2) + 1, $native->power($real));
    }

    public function testFftwKeepsWorkingOverManyCallsAndInstances(): void
    {
        if (!Fftw::available()) {
            self::markTestSkipped('FFTW does not load here (FFI, ffi.enable or libfftw3).');
        }
        $samples = self::noise(256, 6);
        $expected = (new Fft(256, false))->power($samples);
        for ($i = 0; $i < 50; ++$i) {
            $fft = new Fft(256);
            self::assertClose($expected, $fft->power($samples));
            self::assertClose($expected, $fft->power($samples));
        }
    }

    /**
     * @param array{list<float>, list<float>} $expected
     * @param array{list<float>, list<float>} $actual
     */
    private static function assertPairClose(array $expected, array $actual): void
    {
        self::assertClose($expected[0], $actual[0]);
        self::assertClose($expected[1], $actual[1]);
    }

    /**
     * @param list<float> $expected
     * @param list<float> $actual
     */
    private static function assertClose(array $expected, array $actual): void
    {
        self::assertSame(array_keys($expected), array_keys($actual));
        $scale = max(1e-300, ...array_map('abs', $expected));
        foreach ($expected as $k => $value) {
            self::assertEqualsWithDelta($value, $actual[$k], self::TOLERANCE * $scale, "bin $k");
        }
    }

    /**
     * @return list<float>
     */
    private static function noise(int $length, int $seed): array
    {
        mt_srand($seed);
        $samples = [];
        for ($i = 0; $i < $length; ++$i) {
            $samples[] = mt_rand() / mt_getrandmax() * 2 - 1;
        }

        return $samples;
    }

    /**
     * X[k] = Σ x[n]·e^(sign·2πikn/N), directly.
     *
     * @param list<float>      $real
     * @param list<float>|null $imag
     *
     * @return array{list<float>, list<float>}
     */
    private static function dft(array $real, ?array $imag, int $sign): array
    {
        $size = \count($real);
        $re = $im = [];
        for ($k = 0; $k < $size; ++$k) {
            $sumRe = $sumIm = 0.0;
            for ($n = 0; $n < $size; ++$n) {
                $angle = $sign * 2 * M_PI * $k * $n / $size;
                $xr = $real[$n];
                $xi = $imag[$n] ?? 0.0;
                $sumRe += $xr * cos($angle) - $xi * sin($angle);
                $sumIm += $xr * sin($angle) + $xi * cos($angle);
            }
            $re[] = $sumRe;
            $im[] = $sumIm;
        }

        return [$re, $im];
    }
}
