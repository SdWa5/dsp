<?php

namespace App\Controller;

use App\Event\BandLevels;
use App\Event\EventStore;
use App\Event\VenueComparison;
use App\Measurement\Calibration;
use App\Measurement\MeasureSet;
use App\Measurement\Response;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The band levels of the open event beside those of a reference, and the reference as a target curve for the tuning.
 * Errors as in Api::call().
 *
 * @phpstan-import-type Levels from BandLevels
 */
#[Route('/api/event/venue', format: 'json')]
#[AsController]
final readonly class VenueController
{
    public function __construct(
        private EventStore $events,
        #[Autowire('%sdwa5_dsp.calibration_dir%')]
        private string $calibrations,
    ) {
    }

    /**
     * ?session=, the open event by default: {"sets": names without the bad ones, "calibrations": file names}.
     */
    #[Route('', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        return Api::call(function () use ($request): array {
            $session = $request->query->getString('session');

            return [
                'sets' => '' === $session && null === $this->events->current() ? [] : MeasureSet::names($this->events->directory('' === $session ? null : $session)),
                'calibrations' => $this->files(),
            ];
        });
    }

    /**
     * {"set": "stack-after", "ref_set": "top-l" or "", "session", "compare": "stack-final", "compare_ref_set", "pairs":
     * {"1": 1, "2": 3, "3": 2}, "cal": {"2": file name}, for takes made without one}. "set" is of the open event,
     * "compare" of "session", which may be the open event too. A ref_set gives the 1 to 4 kHz level its set is held
     * against. Answers VenueComparison::of() with "warnings".
     */
    #[Route('', methods: ['POST'])]
    public function compare(Request $request): JsonResponse
    {
        return Api::call(function () use ($request): array {
            $body = Api::body($request);
            $calibrations = $this->calibrations($body);
            [$venue, $warnings] = $this->levels($this->events->directory(), Api::text($body, 'set'), Api::text($body, 'ref_set'), $calibrations);
            [$reference, $more] = $this->reference($body, $calibrations);
            $comparison = VenueComparison::of($venue, $reference, self::pairs($body));

            return ['sub' => (object) $comparison['sub'], 'pairs' => (object) $comparison['pairs'], 'bands' => array_map(static fn (array $band): array => ['spots' => (object) $band['spots']] + $band, $comparison['bands'])]
                + $comparison + ['warnings' => array_values(array_unique([...$warnings, ...$more]))];
        });
    }

    /**
     * {"session", "compare", "compare_ref_set", "cal", "name": "hall", "time"}: writes the reference as target-<name>.txt
     * into the open event, where the Tuning page offers it. Answers {"target": the file name}.
     */
    #[Route('/target', methods: ['POST'])]
    public function target(Request $request): JsonResponse
    {
        return Api::call(function () use ($request): array {
            $directory = $this->events->directory();
            $body = Api::body($request);
            $name = Api::text($body, 'name');
            if (!preg_match('/^[a-z0-9][a-z0-9-]*$/D', $name)) {
                throw new \InvalidArgumentException('A target is named with lower case letters, digits and hyphens, such as hall.');
            }
            [$reference] = $this->reference($body, $this->calibrations($body));
            $source = \sprintf('%s of %s', Api::text($body, 'compare'), Api::text($body, 'session') ?: $this->events->current());
            $file = \sprintf('target-%s.txt', $name);
            $handle = @fopen($directory.'/'.$file, 'x') ?: throw new \InvalidArgumentException(\sprintf('%s exists already or cannot be written. Choose another name.', $file));
            $text = VenueComparison::target($reference, $source.', mean over the mics, three bands smoothed');
            $written = fwrite($handle, $text);
            fclose($handle);
            if (\strlen($text) !== $written) {
                throw new \RuntimeException(\sprintf('Cannot write %s.', $file));
            }
            $error = $this->events->note($body['time'] ?? null, 'Target', \sprintf('%s from %s', $file, $source));

            return ['target' => $file] + (null === $error ? [] : ['log_error' => $error]);
        });
    }

    /**
     * @param array<mixed>         $body
     * @param array<int, Response> $calibrations
     *
     * @return array{Levels, list<string>}
     */
    private function reference(array $body, array $calibrations): array
    {
        $session = Api::text($body, 'session');

        return $this->levels($this->events->directory('' === $session ? null : $session), Api::text($body, 'compare'), Api::text($body, 'compare_ref_set'), $calibrations);
    }

    /**
     * @param array<int, Response> $calibrations
     *
     * @return array{Levels, list<string>} the relative levels and what weakens them
     */
    private function levels(string $directory, string $set, string $reference, array $calibrations): array
    {
        $takes = MeasureSet::takes($directory, $set);
        if ('' === $reference || $reference === $set) {
            return [BandLevels::relative(BandLevels::of(array_values($takes), $calibrations)), []];
        }
        $references = MeasureSet::takes($directory, $reference);
        $warnings = [];
        $gains = self::gains($takes);
        foreach (self::gains($references) as $output => $gain) {
            if (isset($gains[$output]) && abs($gains[$output] - $gain) > 0.05) {
                $warnings[] = \sprintf('%1$s played %2$s at %3$+g dB and %4$s at %5$+g dB, which shifts every level of %1$s by the difference.', $set, $output, $gains[$output], $reference, $gain);
            }
        }

        return [BandLevels::relative(BandLevels::of(array_values($takes), $calibrations), BandLevels::of(array_values($references), $calibrations)), $warnings];
    }

    /**
     * @param array<string, array<mixed>> $takes
     *
     * @return array<string, float> dB by output, as the first take played
     */
    private static function gains(array $takes): array
    {
        $gains = [];
        $first = reset($takes);
        foreach (\is_array($first['gains'] ?? null) ? $first['gains'] : [] as $output => $gain) {
            if (\is_array($gain) && is_numeric($gain['to'] ?? null)) {
                $gains[(string) $output] = (float) $gain['to'];
            }
        }

        return $gains;
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<int, int>
     */
    private static function pairs(array $body): array
    {
        $pairs = [];
        foreach (\is_array($body['pairs'] ?? null) ? $body['pairs'] : [] as $input => $partner) {
            $pairs[(int) $input] = \is_int($input) && \is_int($partner) ? $partner : throw new \InvalidArgumentException('"pairs" maps inputs to inputs, such as {"2": 3}.');
        }

        return $pairs;
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<int, Response>
     */
    private function calibrations(array $body): array
    {
        $curves = [];
        foreach (\is_array($body['cal'] ?? null) ? $body['cal'] : [] as $input => $name) {
            if (!\is_int($input) || !\is_string($name) || !\in_array($name, $this->files(), true)) {
                throw new \InvalidArgumentException('"cal" names files of files/calibration/ by input.');
            }
            $curves[$input] = Calibration::read($this->calibrations.'/'.$name);
        }

        return $curves;
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_map(basename(...), glob($this->calibrations.'/*.txt') ?: []);
    }
}
