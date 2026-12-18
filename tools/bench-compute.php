<?php

/**
 * Times the compute workloads of the board offline, without device, capture or bridge: the analyzer frame, the
 * delay search, the FFT and the transfer function of one measured shot. Signals are synthetic pink-ish noise and a
 * delayed copy of it, since the cost of the FFT loops does not depend on the data. Prints one JSON line per
 * workload with every repeat in ms, mean and standard deviation (sample SD, n - 1) of the repeats after the
 * first, the first run of its own (it includes the JIT's compiling), the peak PHP heap, and a checksum of the
 * result with every float rounded to 9 significant digits, so that runs with and without the JIT and on
 * different CPUs can be compared for equal results.
 * "fftw" tells whether the FFTs ran through FFTW (App\Measurement\Fftw); SDWA5_DSP_FFTW=0 keeps them in PHP.
 *
 * Usage:
 *   php tools/bench-compute.php [--jit] [--repeats=3] <workload>...
 *
 * Workloads: fft:<size>, frame:<size>:<mics> (mics against one reference, 1/12 octave, Hann),
 * delay (DelaySearch::find), transfer[:<seconds>] (TransferFunction::analyse of one shot, 3 s at 48 kHz by default;
 * a tuning take's shot records 6 s), wav:<path> (WavReader::read of channel 1 of a recording, best on a copy).
 *
 * --jit switches the JIT on as the commands do (App\Measurement\Jit), so run PHP with
 * -d opcache.enable_cli=1 -d opcache.jit=off -d opcache.jit_buffer_size=64M, or with the board's ini from
 * deploy/vim3/php-cli-sdwa5-dsp.ini. SDWA5_DSP_ROOT points at another checkout's vendor/ and src/, e.g. on the
 * board: SDWA5_DSP_ROOT=/srv/sdwa5-dsp nice -n 19 php /tmp/bench-compute.php --jit frame:65536:1
 */

use App\Measurement\AnalyzerFrame;
use App\Measurement\DelaySearch;
use App\Measurement\Fft;
use App\Measurement\Jit;
use App\Measurement\TransferFunction;
use App\Measurement\WavReader;

$root = getenv('SDWA5_DSP_ROOT') ?: \dirname(__DIR__);
require $root.'/vendor/autoload.php';

$arguments = array_slice($argv, 1);
$jit = in_array('--jit', $arguments, true);
$repeats = 3;
$workloads = [];
foreach ($arguments as $argument) {
    if ('--jit' === $argument) {
        continue;
    }
    if (1 === preg_match('/^--repeats=(\d+)$/', $argument, $match)) {
        $repeats = max(1, (int) $match[1]);
        continue;
    }
    $workloads[] = $argument;
}
if ([] === $workloads) {
    fwrite(\STDERR, "Usage: php tools/bench-compute.php [--jit] [--repeats=3] fft:<size>|frame:<size>:<mics>|delay|transfer[:<seconds>]|wav:<path>...\n");
    exit(2);
}

// Before any measurement class loads, so the JIT compiles their loops
$jitOn = $jit && Jit::enable();

/**
 * Deterministic noise with a gentle low-pass, so that the bands are not all equal.
 *
 * @return list<float>
 */
function noise(int $length, int $seed): array
{
    mt_srand($seed);
    $samples = [];
    $last = 0.0;
    for ($i = 0; $i < $length; ++$i) {
        $last = 0.7 * $last + 0.3 * (mt_rand() / mt_getrandmax() * 2 - 1);
        $samples[] = 0.5 * $last;
    }

    return $samples;
}

/**
 * The reference delayed by $delay samples plus a little independent noise.
 *
 * @param list<float> $reference
 *
 * @return list<float>
 */
function delayed(array $reference, int $delay, int $seed): array
{
    $extra = noise(count($reference), $seed);
    $out = [];
    foreach ($reference as $i => $value) {
        $out[] = 0.8 * ($reference[$i - $delay] ?? 0.0) + 0.01 * $extra[$i];
    }

    return $out;
}

/**
 * The result as a string with every float rounded to 9 significant digits, objects by their public properties.
 */
function digest(mixed $value): string
{
    if (is_float($value)) {
        return sprintf('%.8e', $value);
    }
    if (is_object($value)) {
        $value = get_object_vars($value);
    }
    if (is_array($value)) {
        $parts = [];
        foreach ($value as $key => $item) {
            $parts[] = $key.':'.digest($item);
        }

        return '['.implode(',', $parts).']';
    }

    return var_export($value, true);
}

/**
 * @return Closure(): mixed
 */
function workload(string $name): Closure
{
    if (1 === preg_match('/^fft:(\d+)$/', $name, $match)) {
        $fft = new Fft((int) $match[1]);
        $samples = noise($fft->size, 1);

        return static fn () => $fft->power($samples);
    }
    if (1 === preg_match('/^frame:(\d+):(\d+)$/', $name, $match)) {
        $size = (int) $match[1];
        $reference = noise($size, 1);
        $mics = [];
        for ($mic = 1; $mic <= (int) $match[2]; ++$mic) {
            $mics[$mic] = delayed($reference, 0, 10 + $mic);
        }

        return static fn () => AnalyzerFrame::computeMany($mics, $reference, $size);
    }
    if ('delay' === $name) {
        $reference = noise(DelaySearch::SPAN + DelaySearch::RANGE, 1);
        $mic = array_slice(delayed($reference, 480, 2), DelaySearch::RANGE);

        return static fn () => DelaySearch::find($mic, $reference);
    }
    if (1 === preg_match('/^transfer(?::(\d+))?$/', $name, $match)) {
        $reference = noise((int) ($match[1] ?? 3) * 48000, 1);
        $measured = delayed($reference, 480, 2);
        $function = new TransferFunction();

        return static fn () => $function->analyse($reference, $measured, 48000);
    }
    if (1 === preg_match('/^wav:(.+)$/', $name, $match)) {
        $wav = $match[1];

        return static fn () => WavReader::read($wav)['samples'];
    }
    throw new InvalidArgumentException("Unknown workload $name");
}

foreach ($workloads as $name) {
    $run = workload($name);
    $times = [];
    for ($i = 0; $i <= $repeats; ++$i) {
        $started = hrtime(true);
        $result = $run();
        $times[] = round((hrtime(true) - $started) / 1e6, 1);
    }
    $steady = array_slice($times, 1);
    $mean = array_sum($steady) / count($steady);
    $variance = count($steady) > 1
        ? array_sum(array_map(static fn (float $t): float => ($t - $mean) ** 2, $steady)) / (count($steady) - 1)
        : 0.0;
    echo json_encode([
        'workload' => $name,
        'jit' => $jitOn,
        'fftw' => (new Fft(8))->usesFftw(),
        'php' => PHP_VERSION,
        'first_ms' => $times[0],
        'mean_ms' => round($mean, 1),
        'sd_ms' => round(sqrt($variance), 1),
        'runs_ms' => $steady,
        'peak_heap_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        'checksum' => substr(md5(digest($result)), 0, 12),
    ]), "\n";
}
