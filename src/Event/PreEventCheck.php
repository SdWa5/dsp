<?php

namespace App\Event;

use App\AppVersion;
use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Dcx\Dcx;
use App\Dcx\DcxException;
use App\Dcx\DcxFile;
use App\Measurement\FileLock;
use App\Measurement\Playback;
use App\Preset\MatrixPreset;
use App\Preset\PresetLibrary;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The checks before an event. It changes nothing, and every line runs whatever the others say.
 */
final readonly class PreEventCheck
{
    private const SERVICES = ['sdwa5-dsp-bridge', 'php8.4-fpm', 'caddy'];
    /** Seconds the clocks of the server and the browser may differ */
    private const CLOCK = 60;
    /** Differing settings a line names */
    private const NAMED = 10;

    /**
     * @param \Closure(): (list<string>|null)|null $services the state of each of SERVICES in order, null where systemd
     *                                                       is missing; asks systemctl by default
     */
    public function __construct(
        private AppVersion $version,
        private MatrixPreset $preset,
        private PresetLibrary $presets,
        private ?\Closure $services = null,
    ) {
    }

    /**
     * @param string      $matrix     preset of the 8x8 in files/presets/, without suffix
     * @param string      $dcxPreset  preset of the DCX2496 there
     * @param string|null $version    the version that should run
     * @param int|null    $clientTime unix seconds of the browser
     *
     * @return list<array{key: string, ok: bool|null, text: string}> null means unknown
     */
    public function run(BridgeClient $bridge, Dcx $dcx, string $matrix, string $dcxPreset, ?string $version, ?int $clientTime): array
    {
        $matrixFile = $this->presets->path($matrix, PresetLibrary::MATRIX);
        $dcxFile = $this->presets->path($dcxPreset, PresetLibrary::DCX);
        $busy = FileLock::held(Playback::lockPath($bridge->socketPath()));

        return [
            self::line('version', ...$this->version($version)),
            self::line('take', !$busy, $busy ? 'A take is running.' : 'No take is running.'),
            self::line('restore', ...self::restore($bridge, $busy)),
            self::line('matrix', ...$this->matrix($bridge, $matrix, $matrixFile, $busy)),
            self::line('dcx', ...self::dcx($dcx, $dcxPreset, $dcxFile)),
            self::line('slot', null, self::slot($bridge)),
            self::line('services', ...$this->services()),
            self::line('clock', ...self::clock($clientTime)),
        ];
    }

    /**
     * What the log says about a run.
     *
     * @param list<array{key: string, ok: bool|null, text: string}> $lines
     */
    public static function summary(array $lines): string
    {
        $failed = array_column(array_filter($lines, static fn (array $line): bool => false === $line['ok']), 'key');

        return [] === $failed ? 'passed' : 'failed: '.implode(', ', $failed);
    }

    /**
     * @return array{key: string, ok: bool|null, text: string}
     */
    private static function line(string $key, ?bool $ok, string $text): array
    {
        return ['key' => $key, 'ok' => $ok, 'text' => $text];
    }

    /**
     * @return array{bool|null, string}
     */
    private function version(?string $expected): array
    {
        $current = $this->version->current();
        if (null === $expected) {
            return [null, \sprintf('Version %s runs.', $current)];
        }

        return $expected === $current
            ? [true, \sprintf('Version %s runs.', $current)]
            : [false, \sprintf('Version %s runs, not %s.', $current, $expected)];
    }

    /**
     * @return array{bool|null, string}
     */
    private static function restore(BridgeClient $bridge, bool $busy): array
    {
        if ($busy) {
            return [null, 'Not readable during a take.'];
        }

        return null === (new Playback($bridge))->pending()
            ? [true, 'Nothing to put back.']
            : [false, 'A measurement was cut off and the device is not put back yet.'];
    }

    /**
     * @return array{bool|null, string}
     */
    private function matrix(BridgeClient $bridge, string $name, string $file, bool $busy): array
    {
        if ($busy) {
            return [null, 'Not compared during a take.'];
        }
        try {
            $differences = $this->preset->compare($bridge, (string) file_get_contents($file));
        } catch (BridgeException $e) {
            // Unknown when a take began after the check looked
            return [FileLock::held(Playback::lockPath($bridge->socketPath())) ? null : false, $e->getMessage()];
        } catch (\InvalidArgumentException|\LengthException $e) {
            return [false, $e->getMessage()];
        }
        if ([] === $differences) {
            return [true, \sprintf('The 8x8 holds %s.', $name)];
        }
        $more = \count($differences) - self::NAMED;

        return [false, \sprintf('The 8x8 differs from %s: %s%s', $name, implode(', ', \array_slice($differences, 0, self::NAMED)), $more > 0 ? \sprintf(' and %d more', $more) : '')];
    }

    /**
     * @return array{bool, string}
     */
    private static function dcx(Dcx $dcx, string $name, string $file): array
    {
        try {
            return DcxFile::load($file)->hash() === $dcx->read()->hash()
                ? [true, \sprintf('The DCX2496 holds %s.', $name)]
                : [false, \sprintf('The DCX2496 differs from %s.', $name)];
        } catch (DcxException|\InvalidArgumentException $e) {
            return [false, $e->getMessage()];
        }
    }

    private static function slot(BridgeClient $bridge): string
    {
        try {
            $state = $bridge->request('state');
        } catch (BridgeException $e) {
            return $e->getMessage();
        }
        $number = \is_array($state) ? $state['active_preset'] ?? null : null;
        if (!\is_int($number)) {
            return 'The loaded slot is unknown.';
        }
        // U01 to U20 are the names 0 to 19, F00 is 20
        $name = \is_array($state['preset_names'] ?? null) ? $state['preset_names'][0 === $number ? 20 : $number - 1] ?? '' : '';
        $label = 0 === $number ? 'F00' : \sprintf('U%02d', $number);

        return trim($label.' '.(\is_string($name) ? trim($name) : '')).' is loaded.';
    }

    /**
     * @return array{bool|null, string}
     */
    private function services(): array
    {
        $states = null !== $this->services ? ($this->services)() : self::systemd();
        if (null === $states) {
            return [null, 'systemd does not answer here.'];
        }
        $texts = [];
        $ok = true;
        foreach (self::SERVICES as $i => $service) {
            $state = $states[$i] ?? 'unknown';
            $ok = $ok && 'active' === $state;
            $texts[] = $service.' '.$state;
        }

        return [$ok, implode(', ', $texts)];
    }

    /**
     * @return list<string>|null
     */
    private static function systemd(): ?array
    {
        $systemctl = (new ExecutableFinder())->find('systemctl');
        // Without this directory another init runs, as in a container
        if (null === $systemctl || !is_dir('/run/systemd/system')) {
            return null;
        }
        $process = new Process([$systemctl, 'is-active', ...self::SERVICES], timeout: 10);
        try {
            $process->run();
        } catch (ProcessException) {
            return null;
        }
        $output = trim($process->getOutput());

        return '' === $output ? null : explode("\n", $output);
    }

    /**
     * @return array{bool|null, string}
     */
    private static function clock(?int $clientTime): array
    {
        if (null === $clientTime) {
            return [null, 'The clock is compared only in the browser.'];
        }
        $seconds = time() - $clientTime;
        if (abs($seconds) <= self::CLOCK) {
            return [true, 'The clocks of the board and this browser agree.'];
        }

        return [false, \sprintf(
            'The clock of the board is %d h %d min %s. Log times come from the browser.',
            intdiv(abs($seconds), 3600),
            intdiv(abs($seconds) % 3600, 60),
            $seconds < 0 ? 'behind' : 'ahead',
        )];
    }
}
