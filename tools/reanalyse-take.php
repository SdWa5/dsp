<?php

/**
 * Re-analyses laptop-rig takes of `sdwa5-dsp tune take` from their recordings with the current TransferFunction,
 * as LaptopRig::measure() does after playing, and writes each take's JSON with new shots and warnings to an
 * output directory. Every other key stays as recorded; the source JSON and recording stay untouched.
 * Align takes also get the solution and the predicted sum from full bins, which the session report reads.
 * The recording is read from the take JSON's directory by the basename in its "files.recording".
 * Turn the result into fixtures with tools/take-fixture.sh.
 *
 * Usage: ddev exec php tools/reanalyse-take.php <out dir> <take.json>...
 */

require \dirname(__DIR__).'/vendor/autoload.php';

use App\Measurement\Excitation;
use App\Measurement\Levels;
use App\Measurement\TransferFunction;
use App\Measurement\WavReader;
use App\Tuning\Align;
use App\Tuning\ComplexResponse;
use App\Tuning\LaptopRig;
use App\Tuning\SessionReport;
use App\Tuning\Shot;
use App\Tuning\TakeSet;
use App\Tuning\Tuning;

$args = array_slice($argv, 1);
if (count($args) < 2) {
    fwrite(\STDERR, "Usage: php tools/reanalyse-take.php <out dir> <take.json>...\n");
    exit(2);
}
$outDir = array_shift($args);
if (!is_dir($outDir) && !mkdir($outDir, 0o775, true)) {
    fwrite(\STDERR, "Cannot create $outDir\n");
    exit(1);
}

$function = new TransferFunction();

foreach ($args as $path) {
    $take = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
    if (!is_array($take) || 'laptop' !== ($take['rig'] ?? null)) {
        fwrite(\STDERR, "$path is no laptop-rig take\n");
        exit(1);
    }

    $rate = (int) $take['rate'];
    $length = Excitation::PERIOD * (int) $take['periods'];
    $period = Excitation::pinkPeriod((int) $take['seed'], (float) $take['level']);
    $reference = Excitation::tile($period, $length, LaptopRig::GUARD % Excitation::PERIOD);

    $recordingPath = \dirname($path).'/'.basename((string) $take['files']['recording']);
    $recording = WavReader::read($recordingPath, (int) $take['mic_channel'])['samples'];

    // The warning LaptopRig adds after the analysis is computed again, all others are kept
    $arrivalWarning = '/^Shot .+ arrives -?\d+ samples after its playback/';
    $warnings = array_values(array_filter(
        $take['warnings'],
        static fn (string $warning): bool => 1 !== preg_match($arrivalWarning, $warning),
    ));

    $shots = $transfers = $levels = [];
    foreach ($take['shots'] as $k => $shot) {
        $start = LaptopRig::LEAD + $k * (LaptopRig::GUARD + $length);
        $measured = array_slice($recording, $start + LaptopRig::GUARD, $length);
        if (count($measured) < $length) {
            fwrite(\STDERR, "$recordingPath ends before shot {$shot['label']}\n");
            exit(1);
        }

        $shots[] = new Shot($shot['label'], $shot['outputs']);
        $levels[] = Levels::of($measured);
        $transfers[] = $transfer = $function->analyse($reference, $measured, $rate);

        if (0 === $k && ($transfer->lag < 0 || $transfer->lag > LaptopRig::GUARD / 2)) {
            $warnings[] = sprintf(
                'Shot %s arrives %d samples after its playback, outside 0 to %d. The shots may overlap, check the recording.',
                $shot['label'],
                $transfer->lag,
                LaptopRig::GUARD / 2,
            );
        }
    }
    unset($recording);

    $set = new TakeSet($shots, $transfers, $levels, $warnings, $take['files']);
    $result = array_replace($take, $set->toArray());
    $name = basename($path, '.json');
    if (isset($transfers[1]) && preg_match(SessionReport::ALIGN_TAKES, $name)) {
        $result['align'] = $solution = Align::solveTransfers($transfers[0], $transfers[1]);
        unset($result['align_prediction']);
        if (null !== $solution) {
            $result['align_prediction'] = Tuning::curve(Align::predictedSum(
                ComplexResponse::fromTransfer($transfers[0]),
                ComplexResponse::fromTransfer($transfers[1]),
                (int) round($solution['delay']),
                $solution['invert'],
            ));
        }
    }

    $target = $outDir.'/'.basename($path);
    file_put_contents($target, json_encode($result, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
    echo $target, "\n";
}
