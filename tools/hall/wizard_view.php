<?php

declare(strict_types=1);

use App\Measurement\Calibration;
use App\Measurement\Levels;
use App\Measurement\TransferFunction;
use App\Measurement\WavReader;
use App\Tuning\Mics;
use App\Tuning\Shot;
use App\Tuning\TakeSet;

/**
 * Usage: php tools/hall/wizard_view.php [--system] <take.wav> [<input>:<calibration.txt> ...].
 *
 * Reads hall inputs 1–3 against loopback input 6 and writes the per-mic magnitude
 * and nearest FFT-bin coherence on the wizard grid. --system uses the stored
 * transfer points that system EQ reads back before smoothing.
 */
require dirname(__DIR__, 2).'/vendor/autoload.php';

$args = array_slice($argv, 1);
$system = '--system' === ($args[0] ?? null);
if ($system) {
    array_shift($args);
}
$wav = array_shift($args) ?? throw new InvalidArgumentException('Provide a hall take WAV.');

$inputs = [1, 2, 3];
$calibrations = Calibration::options($args, $inputs);
$recording = WavReader::read($wav, 6);
$rate = $recording['rate'];
// DeviceRig skips the first 0.1 s of its default 6 s capture.
$skip = (int) round($rate * 0.1);
$length = 6 * $rate - $skip;
$reference = array_slice($recording['samples'], $skip, $length);
$function = new TransferFunction();
$curves = [];
foreach ($inputs as $input) {
    $samples = array_slice(WavReader::read($wav, $input)['samples'], $skip, $length);
    $transfer = $function->analyse($reference, $samples, $rate);
    $calibration = $calibrations[$input]['curve'] ?? null;
    $take = new TakeSet(
        [new Shot('offline', [8])],
        [$transfer],
        [Levels::of($samples)],
        calibrations: null === $calibration ? [] : [$calibration],
    );
    $response = Mics::magnitude($system ? TakeSet::fromArray($take->toArray()) : $take, 0, 1 / 12);
    $curves['M'.$input] = [
        'hz' => $response->freqs,
        'db' => $response->db,
        'coherence' => array_map(static fn (float $hz): float => $transfer->at($hz)['coherence'], $response->freqs),
    ];
}

echo json_encode($curves, JSON_THROW_ON_ERROR)."\n";
