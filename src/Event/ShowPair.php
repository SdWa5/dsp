<?php

namespace App\Event;

use App\Bridge\BridgeClient;
use App\Dcx\Dcx;
use App\Dcx\DcxFile;
use App\Measurement\Playback;
use App\Preset\MatrixPreset;
use App\Preset\PresetLibrary;

/**
 * Saves the state of both processors as a preset pair under one name.
 */
final readonly class ShowPair
{
    public function __construct(private MatrixPreset $matrix, private PresetLibrary $presets)
    {
    }

    /**
     * Reads both devices before it writes a file, so a DCX2496 that does not answer leaves no half pair. No take runs
     * meanwhile, and no existing file is overwritten.
     *
     * @return array{matrix: array{file: string, sha256: string}, dcx: array{file: string, sha256: string}} the sha256 of
     *                                                                                                      the DCX2496 is that of its state, as everywhere
     */
    public function save(BridgeClient $bridge, Dcx $dcx, string $name): array
    {
        return (new Playback($bridge))->exclusive(function () use ($bridge, $dcx, $name): array {
            $matrixFile = $this->presets->free($name, PresetLibrary::MATRIX);
            $dcxFile = $this->presets->free($name, PresetLibrary::DCX);
            $dump = $this->matrix->read($bridge);
            $state = $dcx->read();

            $handle = @fopen($matrixFile, 'x') ?: throw new \RuntimeException(\sprintf('Cannot write %s.', basename($matrixFile)));
            $written = fwrite($handle, $dump);
            fclose($handle);
            try {
                if (\strlen($dump) !== $written) {
                    throw new \RuntimeException(\sprintf('Cannot write %s.', basename($matrixFile)));
                }
                DcxFile::save($state, $dcx, $dcxFile);
            } catch (\Throwable $e) {
                // Created a moment ago by this call: without its other half it would only block the name
                unlink($matrixFile);
                throw $e;
            }

            return [
                'matrix' => ['file' => basename($matrixFile), 'sha256' => hash('sha256', $dump)],
                'dcx' => ['file' => basename($dcxFile), 'sha256' => $state->hash()],
            ];
        });
    }
}
