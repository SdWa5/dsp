<?php

/*
 * Records the mics and the reference loop across a whole solo run, which `measure` never captures: from 2 s
 * before the setup until 2 s after the restore. The setup (solo mutes and the trim) and the test tone are written
 * apart, so a pop shows at the event that makes it. With --fade the played output steps from -60 dB to its trimmed
 * gain after the tone is on and back down before it goes off, which tests the fade before it goes into Playback.
 *
 * Prints the event times and, per channel, the loudest 1 ms peak in each event window against the floor before
 * the setup and the steady tone. Saves <save>.wav and <save>.events.json in --dir and refuses existing names, and
 * refuses to start while the realtime analyzer's live capture holds the interface (it never stops it).
 *
 * Runs on the board as the app user, from the notebook (tools/ is not in the release):
 *   scp -i ~/.ssh/id_ed25519_vim3 tools/hall/pop-capture.php khadas@10.42.0.69:/tmp/
 *   ssh -i ~/.ssh/id_ed25519_vim3 khadas@10.42.0.69 \
 *     'cd /srv/sdwa5-dsp && sudo -u sdwa5-dsp php /tmp/pop-capture.php out3 --save=pop-out3-r1'
 *
 * Usage: pop-capture.php <output> [--trim=-30] [--tone=3] [--gap=1.5] [--fade=0] [--save=NAME]
 *                        [--dir=files/measurements/2026-12-16-egitlweg-6-hall] [--channels=1,2,3,6]
 *                        [--reference-output=out7] [--device=plughw:CARD=UMC1820,DEV=0] [--as-measure=1]
 *
 * --as-measure=1 plays through Playback::run with the tone and Solo::fade() exactly as `measure` does (setup, floor
 * and tone in one write, fade in, settle, record, fade out, then tone off, restore and the gains in one write), so a
 * pop of that sequence shows; tone off is marked where the fade out ends, estimated from the recording's end.
 */

declare(strict_types=1);

require getcwd().'/vendor/autoload.php';

use App\Bridge\BridgeClient;
use App\Measurement\Analyzer;
use App\Measurement\Playback;
use App\Measurement\Recorder;
use App\Measurement\Solo;
use App\Measurement\TestTone;
use App\Measurement\WavReader;
use App\Protocol\Channel;
use App\Protocol\Commands;
use App\Protocol\Scale;

const PRE_ROLL = 2.0;
const POST_ROLL = 2.0;
const FADE_FLOOR_DB = -60.0;
const FADE_STEP_SECONDS = 0.05;

/**
 * @return array{output: string, options: array<string, string>}
 */
function arguments(array $argv): array
{
    $options = [
        'trim' => '-30',
        'tone' => '3',
        'gap' => '1.5',
        'fade' => '0',
        'as-measure' => '0',
        'save' => '',
        'dir' => 'files/measurements/2026-12-16-egitlweg-6-hall',
        'channels' => '1,2,3,6',
        'reference-output' => 'out7',
        'device' => 'plughw:CARD=UMC1820,DEV=0',
        'socket' => 'var/bridge.sock',
    ];
    $output = null;
    foreach (array_slice($argv, 1) as $argument) {
        if (1 === preg_match('/^--([a-z-]+)=(.*)$/', $argument, $match)) {
            if (!array_key_exists($match[1], $options)) {
                throw new InvalidArgumentException("Unknown option --{$match[1]}.");
            }
            $options[$match[1]] = $match[2];
            continue;
        }
        if (null !== $output) {
            throw new InvalidArgumentException('Name one output, e.g. out3.');
        }
        $output = $argument;
    }
    if (null === $output || '' === $options['save']) {
        throw new InvalidArgumentException('Usage: pop-capture.php <output> --save=NAME [--trim=-30] [--tone=3] [--gap=1.5] [--fade=0]');
    }

    return ['output' => $output, 'options' => $options];
}

/**
 * Peak of every 1 ms block.
 *
 * @param list<float> $samples
 *
 * @return list<float>
 */
function blockPeaks(array $samples, int $rate): array
{
    $size = intdiv($rate, 1000);
    $peaks = [];
    $count = count($samples);
    for ($start = 0; $start + $size <= $count; $start += $size) {
        $peak = 0.0;
        for ($index = $start; $index < $start + $size; ++$index) {
            $value = abs($samples[$index]);
            if ($value > $peak) {
                $peak = $value;
            }
        }
        $peaks[] = $peak;
    }

    return $peaks;
}

/**
 * @param list<float> $peaks
 *
 * @return list<float>
 */
function between(array $peaks, float $from, float $to): array
{
    $first = max(0, (int) floor($from * 1000));
    $last = min(count($peaks), (int) ceil($to * 1000));

    return $last > $first ? array_slice($peaks, $first, $last - $first) : [];
}

/**
 * @param list<float> $values
 */
function percentile(array $values, float $share): float
{
    if ([] === $values) {
        return 0.0;
    }
    sort($values);

    return $values[(int) min(count($values) - 1, floor($share * (count($values) - 1)))];
}

function db(float $value): float
{
    return 20.0 * log10(max($value, 1e-9));
}

['output' => $outputName, 'options' => $options] = arguments($argv);

$dir = rtrim($options['dir'], '/');
$wav = "{$dir}/{$options['save']}.wav";
$eventsFile = "{$dir}/{$options['save']}.events.json";
foreach ([$wav, $eventsFile] as $path) {
    if (file_exists($path)) {
        throw new RuntimeException("{$path} exists; choose another --save.");
    }
}

$trim = (float) $options['trim'];
$toneSeconds = (float) $options['tone'];
$gap = (float) $options['gap'];
$fade = (float) $options['fade'];
$channels = array_map('intval', explode(',', $options['channels']));
$output = Channel::parse($outputName);
$reference = Channel::parse($options['reference-output']);
if (0.0 === $trim) {
    throw new InvalidArgumentException('Use a trim other than 0, so the target gain of the fade is known.');
}

// It records without handing over the interface, so a listening analyzer refuses it before any write
(new Analyzer(getcwd().'/var/analyzer'))->refuseWhileLive();

$bridge = new BridgeClient($options['socket']);
$state = $bridge->request('state');
if (!is_array($state)) {
    throw new RuntimeException('The bridge sent no device state.');
}
$solo = Solo::plan($state, [$output], $trim, $reference);
$tone = TestTone::parse('pink', $solo->original->freq);
$targetDb = $solo->gains[$output]['to'];

$fadeSeconds = $fade > 0.0 ? 2 * $fade + 1.0 : 0.0;
$planned = PRE_ROLL + 1.0 + $gap + $toneSeconds + $gap + 1.5 + POST_ROLL + $fadeSeconds;
$recordSeconds = (int) ceil($planned + 1.0);

$recorder = new Recorder($options['device'], max($channels));
$process = $recorder->start($recordSeconds, $wav);
$zero = microtime(true);
$events = [];
$mark = static function (string $name) use (&$events, $zero): void {
    $events[$name] = round(microtime(true) - $zero, 3);
};

$asMeasure = '1' === $options['as-measure'];
$playback = new Playback($bridge, quiet: $asMeasure ? Playback::QUIET : 0.0);
$ramp = static function (float $from, float $to) use ($playback, $output, $fade): void {
    $steps = max(2, (int) round($fade / FADE_STEP_SECONDS));
    for ($step = 1; $step <= $steps; ++$step) {
        $began = microtime(true);
        $db = $from + ($to - $from) * $step / $steps;
        $playback->apply([Commands::gain($output, Scale::dbToGain($db))], 0.0);
        $rest = $fade / $steps - (microtime(true) - $began);
        if ($rest > 0) {
            usleep((int) ($rest * 1e6));
        }
    }
};

usleep((int) (PRE_ROLL * 1e6));
if ($asMeasure) {
    $mark('setup');
    $events['tone on'] = $events['setup'];
    $playback->run($solo->setup, $tone, $solo->original, $solo->restore, 0.5, static function () use ($toneSeconds, $mark): bool {
        $mark('recording');
        usleep((int) ($toneSeconds * 1e6));
        $mark('recording end');

        return true;
    }, $solo->fade($fade));
    $events['tone off'] = round($events['recording end'] + $fade, 3);
    $mark('restore');
} else {
    $mark('setup');
    $playback->run($solo->setup, $solo->original, $solo->original, $solo->restore, 0.0, static function () use (
        $playback, $tone, $solo, $output, $gap, $toneSeconds, $fade, $targetDb, $ramp, $mark
    ): bool {
        $mark('setup done');
        if ($fade > 0.0) {
            $playback->apply([Commands::gain($output, Scale::dbToGain(FADE_FLOOR_DB))], 0.0);
            $mark('gain to floor');
        }
        usleep((int) ($gap * 1e6));
        $mark('tone on');
        $playback->apply([$tone->frame()], 0.0);
        if ($fade > 0.0) {
            $mark('fade in');
            $ramp(FADE_FLOOR_DB, $targetDb);
            $mark('fade in done');
        }
        usleep((int) ($toneSeconds * 1e6));
        if ($fade > 0.0) {
            $mark('fade out');
            $ramp($targetDb, FADE_FLOOR_DB);
            $mark('fade out done');
        }
        $mark('tone off');
        $playback->apply([$solo->original->frame()], 0.0);
        usleep((int) ($gap * 1e6));
        $mark('restore');

        return true;
    });
    $mark('restore done');
}
$process->wait();
$recorder->check($process);

file_put_contents($eventsFile, json_encode([
    'output' => $outputName,
    'trim' => $trim,
    'target_db' => $targetDb,
    'fade' => $fade,
    'as_measure' => $asMeasure,
    'tone' => $toneSeconds,
    'gap' => $gap,
    'channels' => $channels,
    'events' => $events,
    'time' => date(DATE_ATOM),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");

$rows = [];
foreach ($channels as $channel) {
    $recording = WavReader::read($wav, $channel);
    $peaks = blockPeaks($recording['samples'], $recording['rate']);
    $floor = percentile(between($peaks, 0.3, $events['setup'] - 0.1), 0.99);
    $steady = $asMeasure
        ? percentile(between($peaks, $events['recording'], $events['recording end']), 0.99)
        : percentile(between($peaks, $events['tone on'] + ($fade > 0.0 ? 2 * $fade : 0.0) + 0.5, $events['tone off'] - 0.2 - $fade), 0.99);
    $row = ['ch' => $channel, 'floor' => db($floor), 'steady' => db($steady)];
    foreach (['setup', 'tone on', 'tone off', 'restore'] as $event) {
        $window = between($peaks, $events[$event] - 0.05, $events[$event] + 0.5);
        $row[$event] = db([] === $window ? 0.0 : max($window));
    }
    $rows[] = $row;
}

printf("events (s after arecord start): %s\n", json_encode($events));
printf("%-3s %8s %8s | %-21s %-21s %-21s %-21s\n", 'ch', 'floor', 'steady', 'setup', 'tone on', 'tone off', 'restore');
foreach ($rows as $row) {
    $cells = [];
    foreach (['setup', 'tone on', 'tone off', 'restore'] as $event) {
        $cells[] = sprintf('%6.1f (%+5.1f/%+5.1f)', $row[$event], $row[$event] - $row['floor'], $row[$event] - $row['steady']);
    }
    printf("%-3d %8.1f %8.1f | %s\n", $row['ch'], $row['floor'], $row['steady'], implode(' ', $cells));
}
echo "Cells: loudest 1 ms peak in dBFS from 50 ms before to 500 ms after the event (above the floor / above the steady tone p99).\n";
echo "Saved {$wav} and {$eventsFile}.\n";
