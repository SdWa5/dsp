<?php

namespace App\Controller;

use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Dcx\Dcx;
use App\Dcx\DcxException;
use App\Dcx\DcxPort;
use App\Event\Arrivals;
use App\Event\EventStore;
use App\Event\PreEventCheck;
use App\Event\ShowPair;
use App\Measurement\MeasureSet;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The event of the evening: open one, append to its log, note where the mics stand and check the rig before it. Every
 * call but the check, the arrivals and the pair answers with the whole event, {"current", "sessions", "rows", "spots"}, where "rows" is empty and "spots" null without an open one.
 *
 * Errors are {"error"}: 400 for a wrong request, 409 without an open event, 500 when a file cannot be written.
 */
#[Route('/api/event', format: 'json')]
#[AsController]
final readonly class EventController
{
    public function __construct(
        private EventStore $events,
        private PreEventCheck $check,
        private BridgeClient $bridge,
        private DcxPort $port,
        private ShowPair $pair,
    ) {
    }

    #[Route('', methods: ['GET'])]
    public function read(): JsonResponse
    {
        return $this->call(static fn () => null);
    }

    /**
     * {"slug": "2026-12-19-krampustek"}: opens that event and creates it when it is new.
     */
    #[Route('/open', methods: ['POST'])]
    public function open(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): void {
            $this->events->open(self::text(self::body($request), 'slug'));
        });
    }

    /**
     * {"time": "18:05", "step", "note"}: appends a row to the log, with the time of the browser.
     */
    #[Route('/log', methods: ['POST'])]
    public function log(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): void {
            $body = self::body($request);
            $this->events->log(self::text($body, 'time'), self::text($body, 'step'), self::text($body, 'note'));
        });
    }

    /**
     * {"time", "temperature_c": 20, "inputs": {"1": {"mic", "spot", "distance_cm", "height_cm"}}}: stores the mic places
     * and logs them.
     */
    #[Route('/spots', methods: ['POST'])]
    public function spots(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): void {
            $body = self::body($request);
            $time = self::text($body, 'time');
            EventStore::checkTime($time);
            $this->events->saveSpots($body);
            $spots = $this->events->spots();
            $this->events->log($time, 'Distances', self::describe($spots));
        });
    }

    /**
     * {"matrix": 8x8 preset, "dcx": DCX2496 preset, "version": the one that should run or "", "time": unix seconds of the
     * browser, "clock": "18:05" to log the result in the open event}. Changes nothing on the devices and answers {"lines":
     * PreEventCheck::run()}, plus "log_error" when the log failed.
     */
    #[Route('/check', methods: ['POST'])]
    public function check(Request $request): JsonResponse
    {
        try {
            $body = self::body($request);
            $matrix = self::text($body, 'matrix');
            $dcxPreset = self::text($body, 'dcx');
            $version = self::text($body, 'version');
            $time = $body['time'] ?? null;
            if (!\is_int($time)) {
                throw new \InvalidArgumentException('"time" must be unix seconds.');
            }
            $lines = $this->port->with(fn (Dcx $dcx): array => $this->check->run($this->bridge, $dcx, $matrix, $dcxPreset, '' === $version ? null : $version, $time));
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        }
        $logError = $this->events->note($body['clock'] ?? null, 'Check', PreEventCheck::summary($lines));

        return new JsonResponse(['lines' => $lines] + (null === $logError ? [] : ['log_error' => $logError]));
    }

    /**
     * {"set": "top-l"}: holds the arrivals of that set against the taped distances and answers Arrivals::of(). The set
     * must play a top (Out5 or Out6), since a sub alone gives no usable arrival.
     */
    #[Route('/arrivals', methods: ['POST'])]
    public function arrivals(Request $request): JsonResponse
    {
        return Api::call(function () use ($request): array {
            $name = Api::text(Api::body($request), 'set');
            $takes = array_values(MeasureSet::takes($this->events->directory(), $name));
            $played = \is_array($takes[0]['played'] ?? null) ? $takes[0]['played'] : [];
            if ([] === array_diff(array_intersect($played, ['Out5', 'Out6']), [$takes[0]['reference'] ?? null])) {
                throw new \InvalidArgumentException(\sprintf('The set "%s" plays no top (Out5 or Out6), and subs alone give no usable arrival.', $name));
            }
            $result = Arrivals::of($takes, $this->events->spots());

            return ['mics' => (object) $result['mics']] + $result;
        });
    }

    /**
     * {"time", "suffix": "" or "2"}: saves both processors as the preset pair <event> or <event>-<suffix> and logs it.
     * Answers ShowPair::save(), plus "log_error" when the log failed. 409 when the DCX2496 does not answer or a take runs.
     */
    #[Route('/pair', methods: ['POST'])]
    public function pair(Request $request): JsonResponse
    {
        return Api::call(function () use ($request): array {
            $body = Api::body($request);
            $suffix = Api::text($body, 'suffix');
            if (!preg_match('/^([a-z0-9][a-z0-9-]*)?$/D', $suffix)) {
                throw new \InvalidArgumentException('A suffix takes lower case letters, digits and hyphens, such as 2.');
            }
            $name = basename($this->events->directory()).('' === $suffix ? '' : '-'.$suffix);
            try {
                $saved = $this->port->with(fn (Dcx $dcx): array => $this->pair->save($this->bridge, $dcx, $name));
            } catch (DcxException $e) {
                throw new BridgeException($e->getMessage(), 409, $e);
            }
            $error = $this->events->note($body['time'] ?? null, 'Show pair', \sprintf('%s sha256 %s; %s sha256 %s', $saved['matrix']['file'], $saved['matrix']['sha256'], $saved['dcx']['file'], $saved['dcx']['sha256']));

            return $saved + (null === $error ? [] : ['log_error' => $error]);
        });
    }

    /**
     * @param array{temperature_c: float, inputs: array<int, array{mic: string, spot: string, distance_cm: float|null, height_cm: float|null}>} $spots
     */
    private static function describe(array $spots): string
    {
        $parts = [];
        foreach ($spots['inputs'] as $input => $spot) {
            $parts[] = \sprintf(
                'IN%d %s: %s cm, height %s cm',
                $input,
                trim($spot['mic'].' '.$spot['spot']),
                $spot['distance_cm'] ?? '?',
                $spot['height_cm'] ?? '?',
            );
        }
        $parts[] = \sprintf('air %s °C', $spots['temperature_c']);

        return implode('; ', $parts);
    }

    /**
     * @param \Closure(): (void|null) $call
     */
    private function call(\Closure $call): JsonResponse
    {
        try {
            $call();
            $current = $this->events->current();

            return new JsonResponse([
                'current' => $current,
                'sessions' => $this->events->sessions(),
                'rows' => null === $current ? [] : $this->events->rows(),
                'spots' => null === $current ? null : $this->events->spots(),
            ]);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 409 === $e->getCode() ? 409 : 500);
        }
    }

    /**
     * @return array<mixed>
     */
    private static function body(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('The body must be a JSON object.', 0, $e);
        }
    }

    /**
     * @param array<mixed> $body
     */
    private static function text(array $body, string $key): string
    {
        $value = $body[$key] ?? '';

        return \is_string($value) ? $value : throw new \InvalidArgumentException(\sprintf('"%s" must be a text.', $key));
    }
}
