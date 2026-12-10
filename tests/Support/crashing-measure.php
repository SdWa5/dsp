<?php

/*
 * A take that dies by SIGKILL during its recording, as a crash would, for BenchTest: it plays Out7 alone on the
 * bridge at argv[1] with Out6 as the reference and leaves the restore file behind.
 */

use App\Bridge\BridgeClient;
use App\Measurement\Playback;
use App\Measurement\Solo;
use App\Measurement\TestTone;
use App\Protocol\Channel;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$bridge = new BridgeClient($argv[1]);
$state = $bridge->request('state');
if (!is_array($state)) {
    fwrite(STDERR, "The bridge sent no device state.\n");
    exit(1);
}
$solo = Solo::plan($state, [Channel::parse('out7')], -20.0, Channel::parse('out6'));

(new Playback($bridge))->run(
    $solo->setup,
    TestTone::parse('pink', $solo->original->freq),
    $solo->original,
    $solo->restore,
    0.0,
    static fn () => posix_kill(posix_getpid(), SIGKILL),
);
