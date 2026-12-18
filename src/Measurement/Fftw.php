<?php

namespace App\Measurement;

/**
 * FFTW 3 (libfftw3.so.3, Debian package libfftw3-double3) through PHP's FFI, the fast path of Fft.
 *
 * On the VIM3 a power spectrum of 65536 points takes ca. 16 ms this way against ca. 104 ms for the PHP FFT with
 * the JIT, of which FFTW itself needs ca. 2 ms and the rest goes into copying between PHP arrays and C memory
 * (docs/vim3.md#compute). The copies go through pack() and FFI::memcpy() in one call each way.
 *
 * create() gives null where FFI is not loaded, where ffi.enable forbids FFI::cdef() (Debian's "preload" allows it
 * in the CLI only, so PHP-FPM always falls back), where the library is missing, or where SDWA5_DSP_FFTW is 0
 * (.env.local or the environment); Fft then uses its own FFT. The
 * plans use FFTW_ESTIMATE, which plans in a few ms without touching the buffers, and are made on first use.
 * One instance serves one size and is not reentrant, as Fft is not.
 */
final class Fftw
{
    private const LIBRARY = 'libfftw3.so.3';
    private const ESTIMATE = 64;
    private const FORWARD = -1;
    private const BACKWARD = 1;
    private const HEADER = <<<'C'
        typedef double fftw_complex[2];
        typedef struct fftw_plan_s *fftw_plan;
        void *fftw_malloc(size_t n);
        void fftw_free(void *p);
        fftw_plan fftw_plan_dft_r2c_1d(int n, double *in, fftw_complex *out, unsigned flags);
        fftw_plan fftw_plan_dft_1d(int n, fftw_complex *in, fftw_complex *out, int sign, unsigned flags);
        void fftw_execute(const fftw_plan p);
        void fftw_destroy_plan(fftw_plan p);
        C;

    private static \FFI|false|null $library = null;

    /** 2·size doubles: the real input of the r2c plan, or the interleaved complex input */
    private readonly \FFI\CData $in;
    /** 2·size doubles: the interleaved complex output */
    private readonly \FFI\CData $out;
    /** @var array<string, \FFI\CData> plans by kind: r2c, forward, backward */
    private array $plans = [];

    /**
     * @param positive-int $size
     */
    private function __construct(private readonly \FFI $ffi, private readonly int $size)
    {
        $this->in = $ffi->cast('double *', $ffi->fftw_malloc(16 * $size));
        $this->out = $ffi->cast('double *', $ffi->fftw_malloc(16 * $size));
    }

    public function __destruct()
    {
        foreach ($this->plans as $plan) {
            $this->ffi->fftw_destroy_plan($plan);
        }
        $this->ffi->fftw_free($this->in);
        $this->ffi->fftw_free($this->out);
    }

    /**
     * An FFTW transform of $size points, or null where FFTW cannot be loaded.
     *
     * @param positive-int $size
     */
    public static function create(int $size): ?self
    {
        $library = self::library();

        return null === $library ? null : new self($library, $size);
    }

    public static function available(): bool
    {
        return null !== self::library();
    }

    /**
     * Power |X[k]|² of the bins 0..size/2 of a real signal of exactly size samples, as Fft::power().
     *
     * @param list<float> $samples
     *
     * @return list<float>
     */
    public function power(array $samples): array
    {
        $bins = $this->realForward($samples);
        $power = [];
        for ($k = 1, $end = $this->size + 2; $k < $end; $k += 2) {
            $power[] = $bins[$k] * $bins[$k] + $bins[$k + 1] * $bins[$k + 1];
        }

        return $power;
    }

    /**
     * The unnormalized complex transform of exactly size values, forward with e^(-2πikn/N) or, with $inverse,
     * backward with e^(2πikn/N), as Fft's own loop. A real forward input goes through the r2c plan and gets the
     * upper half as the complex conjugates of the lower.
     *
     * @param list<float>      $real
     * @param list<float>|null $imag
     *
     * @return array{list<float>, list<float>} real and imaginary part of the bins 0..size-1
     */
    public function transform(array $real, ?array $imag, bool $inverse): array
    {
        $size = $this->size;
        $re = $im = [];
        if (null === $imag && !$inverse) {
            $bins = $this->realForward($real);
            for ($k = 1, $end = $size + 2; $k < $end; $k += 2) {
                $re[] = $bins[$k];
                $im[] = $bins[$k + 1];
            }
            for ($k = ($size >> 1) - 1; $k >= 1; --$k) {
                $re[] = $re[$k];
                $im[] = -$im[$k];
            }

            return [$re, $im];
        }

        $pairs = [];
        foreach ($real as $n => $value) {
            $pairs[] = $value;
            $pairs[] = null === $imag ? 0.0 : $imag[$n];
        }
        \FFI::memcpy($this->in, pack('d*', ...$pairs), 16 * $size);
        $this->ffi->fftw_execute($this->plan($inverse ? 'backward' : 'forward'));
        $bins = self::doubles($this->out, 2 * $size);
        for ($k = 1, $end = 2 * $size + 1; $k < $end; $k += 2) {
            $re[] = $bins[$k];
            $im[] = $bins[$k + 1];
        }

        return [$re, $im];
    }

    /**
     * The r2c transform of a real signal: the interleaved real and imaginary parts of the bins 0..size/2, keyed
     * from 1 as unpack() gives them.
     *
     * @param list<float> $samples
     *
     * @return array<int, float>
     */
    private function realForward(array $samples): array
    {
        \FFI::memcpy($this->in, pack('d*', ...$samples), 8 * $this->size);
        $this->ffi->fftw_execute($this->plan('r2c'));

        return self::doubles($this->out, $this->size + 2);
    }

    private function plan(string $kind): \FFI\CData
    {
        if (!isset($this->plans[$kind])) {
            $complexIn = $this->ffi->cast('fftw_complex *', $this->in);
            $complexOut = $this->ffi->cast('fftw_complex *', $this->out);
            $this->plans[$kind] = 'r2c' === $kind
                ? $this->ffi->fftw_plan_dft_r2c_1d($this->size, $this->in, $complexOut, self::ESTIMATE)
                : $this->ffi->fftw_plan_dft_1d($this->size, $complexIn, $complexOut, 'forward' === $kind ? self::FORWARD : self::BACKWARD, self::ESTIMATE);
        }

        return $this->plans[$kind];
    }

    /**
     * $count doubles from C memory, keyed from 1.
     *
     * @param positive-int $count
     *
     * @return array<int, float>
     */
    private static function doubles(\FFI\CData $buffer, int $count): array
    {
        $values = unpack('d*', \FFI::string($buffer, 8 * $count));
        if (false === $values) {
            throw new \RuntimeException('Cannot read the FFTW output.');
        }

        return $values;
    }

    /**
     * False when SDWA5_DSP_FFTW is 0: Symfony's dotenv fills $_SERVER and $_ENV, a plain script has getenv().
     */
    private static function enabled(): bool
    {
        $value = $_SERVER['SDWA5_DSP_FFTW'] ?? $_ENV['SDWA5_DSP_FFTW'] ?? getenv('SDWA5_DSP_FFTW');

        return '0' !== (\is_scalar($value) ? trim((string) $value) : '');
    }

    private static function library(): ?\FFI
    {
        if (null === self::$library) {
            try {
                self::$library = self::enabled() && \extension_loaded('ffi') ? \FFI::cdef(self::HEADER, self::LIBRARY) : false;
            } catch (\Throwable) {
                // FFI\Exception: ffi.enable forbids FFI::cdef() here, or the library is missing
                self::$library = false;
            }
        }

        return false === self::$library ? null : self::$library;
    }
}
