<?php

namespace App\Controller;

use App\Automation\RiderSettings;
use App\Bridge\BridgeClient;
use App\Bridge\BridgeException;
use App\Bridge\CommandMap;
use App\Discovery\Discovery;
use App\Model\Device;
use App\Protocol\Frame;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * JSON API of the web editor. Preset inspection is local; device operations use the bridge.
 * Errors are {"error": "..."} with
 * 400 (bad request), 409 (device not connected), 503 (bridge not running) or 504 (bridge timeout).
 */
#[Route('/api', format: 'json')]
#[AsController]
final class ApiController
{
    public function __construct(
        private readonly BridgeClient $bridge,
        private readonly Discovery $discovery,
        #[Autowire('%sdwa5_dsp.factory_config%')]
        private readonly string $factoryConfig,
    ) {
    }

    #[Route('/status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return $this->call(fn (): mixed => $this->bridge->request('status'));
    }

    #[Route('/state', methods: ['GET'])]
    public function state(): JsonResponse
    {
        return $this->call(fn (): mixed => $this->bridge->request('state'));
    }

    /**
     * One command {"command": "mute", "args": {"channel": 8, "on": true}} or a list of them in "commands".
     */
    #[Route('/write', methods: ['POST'])]
    public function write(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): mixed {
            $body = self::body($request);
            $commands = \is_array($body['commands'] ?? null) ? $body['commands'] : [$body];
            $frames = [];
            foreach ($commands as $command) {
                if (!\is_array($command) || !\is_string($command['command'] ?? null)) {
                    throw new BridgeException('Every command needs a "command" name.', 400);
                }
                $args = $command['args'] ?? [];
                if (!\is_array($args)) {
                    throw new BridgeException('"args" must be an object.', 400);
                }
                try {
                    $frames[] = CommandMap::build($command['command'], $args);
                } catch (\InvalidArgumentException $e) {
                    throw new BridgeException($e->getMessage(), 400, $e);
                }
            }

            return $this->bridge->request('write', ['frames' => array_map(self::hex(...), $frames)]);
        });
    }

    /** Guarded live-setting replay. Conflicts reject the whole patch before any write is queued. */
    #[Route('/history', methods: ['POST'])]
    public function history(Request $request): JsonResponse
    {
        return $this->call(fn (): mixed => $this->bridge->request('history', self::body($request)));
    }

    /**
     * Starts or changes the gain rider of an input: {"channel": 0, "settings": {"target": -18, ...}}, see
     * RiderSettings::fromArray() for the keys. The rider runs in the bridge.
     */
    #[Route('/ride', methods: ['POST'])]
    public function ride(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): mixed {
            $body = self::body($request);

            return $this->bridge->request('ride', ['channel' => $body['channel'] ?? null, 'settings' => $body['settings'] ?? []]);
        });
    }

    #[Route('/unride', methods: ['POST'])]
    public function unride(Request $request): JsonResponse
    {
        return $this->call(fn (): mixed => $this->bridge->request('unride', ['channel' => self::body($request)['channel'] ?? null]));
    }

    #[Route('/connect', methods: ['POST'])]
    public function connect(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): mixed {
            $target = self::body($request)['target'] ?? null;

            return $this->bridge->request('connect', null === $target ? [] : ['target' => $target]);
        });
    }

    #[Route('/disconnect', methods: ['POST'])]
    public function disconnect(): JsonResponse
    {
        return $this->call(fn (): mixed => $this->bridge->request('disconnect'));
    }

    #[Route('/refresh', methods: ['POST'])]
    public function refresh(): JsonResponse
    {
        return $this->call(fn (): mixed => $this->bridge->request('refresh'));
    }

    /**
     * Searches USB and the local networks. The device the bridge is connected to is not contacted
     * again, it is listed as it is.
     */
    #[Route('/discover', methods: ['POST'])]
    public function discover(): JsonResponse
    {
        try {
            $status = $this->bridge->request('status');
        } catch (BridgeException) {
            $status = null;
        }
        $current = null;
        $transport = \is_array($status) && true === ($status['connected'] ?? false) && \is_string($status['transport'] ?? null) ? $status['transport'] : '';
        if (preg_match('#^tcp://(.+):(\d+)$#', $transport, $m)) {
            $current = ['target' => '9761' === $m[2] ? $m[1] : $m[1].':'.$m[2], 'kind' => 'tcp', 'info' => (string) ($status['info'] ?? ''), 'busy' => false, 'connected' => true];
        }
        try {
            $networks = array_map(strval(...), $this->discovery->subnets());
            $devices = null === $current ? $this->discovery->scan() : [$current, ...$this->discovery->scan([$current['target']])];
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        }
        if (null !== $current) {
            // USB first as in the scan, the connected network device ahead of the other network devices
            usort($devices, static fn (array $a, array $b): int => ('usb' === $b['kind']) <=> ('usb' === $a['kind']));
        }

        return new JsonResponse(['networks' => $networks, 'devices' => $devices]);
    }

    /**
     * Sends every setting of a preset file (request body) to the device: a sdwa5-dsp JSON file, a raw dump of
     * `sdwa5-dsp:dump` or a .prs file of the vendor editor, told apart by size and the vendor magic. The gain riders of the file then replace the running
     * ones, after the gains they start from. A file without riders, as every dump, vendor file and sdwa5-dsp file from
     * before 0.43.0, stops them, as a recall of a user preset stored without riders does.
     */
    #[Route('/upload', methods: ['POST'])]
    public function upload(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): mixed {
            [, $frames, $riders] = $this->preset($request->getContent());
            // A running rider would go on writing gains between the frames
            $this->bridge->request('riders', ['riders' => []]);
            $result = $this->bridge->request('write', ['frames' => array_map(self::hex(...), $frames)]);
            $this->bridge->request('riders', ['riders' => $riders]);

            return $result;
        });
    }

    /** Inspect a validated preset without contacting the bridge or changing live settings. */
    #[Route('/preset', methods: ['POST'])]
    public function inspectPreset(Request $request): JsonResponse
    {
        return $this->call(function () use ($request): array {
            $file = $request->getContent();
            [$device, , $riders] = $this->preset($file);
            $state = $device->toArray();
            if (Device::isVendorPreset($file)) {
                // Frequency is in the absent footer too. Do not display the parser's factory fallback as file evidence.
                $state['tone_freq'] = null;
            }

            return ['device' => $state, 'riders' => array_map(
                static fn (array $settings): array => RiderSettings::fromArray($settings['channel'], $settings)->toArray(),
                $riders,
            )];
        });
    }

    /**
     * Construct commands for validation only. Inspection and upload accept exactly the same files.
     *
     * @return array{Device, list<Frame>, list<array<string, mixed>>}
     */
    private function preset(string $file): array
    {
        try {
            $device = match (true) {
                Device::isVendorPreset($file) => Device::fromVendorPreset($file, (string) file_get_contents($this->factoryConfig)),
                Device::isDump($file) => Device::fromDump($file),
                default => Device::fromJson($file),
            };
            $frames = $device->allFrames();
            $riders = Device::isVendorPreset($file) || Device::isDump($file) ? [] : (json_decode($file, true, 64, \JSON_THROW_ON_ERROR)['riders'] ?? []);
            if (!\is_array($riders) || !array_is_list($riders)) {
                throw new \InvalidArgumentException('"riders" must be a list.');
            }
            // Checked before the first write, so a bad rider leaves the device as it is
            foreach ($riders as $settings) {
                $channel = \is_array($settings) ? $settings['channel'] ?? null : null;
                if (!\is_int($channel) || $channel < 0 || $channel > 7) {
                    throw new \InvalidArgumentException('every rider needs a "channel", an input index 0..7.');
                }
                RiderSettings::fromArray($channel, $settings);
            }
        } catch (\JsonException|\InvalidArgumentException|\LengthException|\OutOfRangeException $e) {
            // Out of range: a value in the file that no command can carry, e.g. a gain above +12 dB
            throw new BridgeException('Not a valid preset file: '.$e->getMessage(), 400, $e);
        }

        return [$device, $frames, $riders];
    }

    /**
     * The live state as a preset file, with the settings of the running gain riders.
     */
    #[Route('/download', methods: ['GET'])]
    public function download(): Response
    {
        try {
            $state = $this->bridge->request('state');
            $status = $this->bridge->request('status');
        } catch (BridgeException $e) {
            return self::error($e);
        }
        $riders = \is_array($status) && \is_array($status['riders'] ?? null) ? $status['riders'] : [];
        $json = json_encode(
            ['format' => Device::FILE_FORMAT, 'version' => Device::FILE_VERSION, 'device' => $state, 'riders' => $riders],
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR,
        );
        $name = \is_array($state) && \is_string($state['preset_name'] ?? null) && '' !== trim($state['preset_name']) ? trim($state['preset_name']) : 'preset';

        return new Response($json, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => \sprintf('attachment; filename="%s.json"', preg_replace('/[^A-Za-z0-9._-]+/', '_', $name)),
        ]);
    }

    /**
     * @param \Closure(): mixed $call
     */
    private function call(\Closure $call): JsonResponse
    {
        try {
            return new JsonResponse($call());
        } catch (BridgeException $e) {
            return self::error($e);
        }
    }

    private static function error(BridgeException $e): JsonResponse
    {
        $code = \in_array($e->getCode(), [400, 409, 503, 504], true) ? $e->getCode() : 500;

        return new JsonResponse(['error' => $e->getMessage()], $code);
    }

    /**
     * @return array<mixed>
     */
    private static function body(Request $request): array
    {
        if ('' === $request->getContent()) {
            return [];
        }
        try {
            $body = $request->toArray();
        } catch (\Throwable $e) {
            throw new BridgeException('The body must be a JSON object.', 400, $e);
        }

        return $body;
    }

    private static function hex(Frame $frame): string
    {
        return bin2hex(\chr($frame->cmd).$frame->data);
    }
}
