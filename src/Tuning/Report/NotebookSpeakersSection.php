<?php

namespace App\Tuning\Report;

use App\Tuning\SessionCharts;

/**
 * Notebook speakers: the built-in speakers by both mics, one panel per mic.
 */
final class NotebookSpeakersSection implements ReportSection
{
    public const HEADSET = ['notebook-headset-1', 'notebook-headset-2', 'notebook-headset-3'];
    public const INTERNAL = ['notebook-internal-1', 'notebook-internal-2', 'notebook-internal-3'];

    /**
     * The notebook's built-in speakers, three takes per mic at Master 0 dB with the Bose amplifier chain muted:
     * notebook-headset-1 to 3 by the headset mic on the Front Mic jack and notebook-internal-1 to 3 by the built-in
     * mic, one panel per mic.
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>}
     */
    public function build(SessionTakes $takes): array
    {
        $section = Sections::section(
            'notebook-speakers',
            'Notebook speakers',
            'Both mics hear the small drivers only from about 1 kHz up; below that the lines are the room floor. A thin band means the takes repeat.',
            '1/12-octave smoothed |H| of the left (Out1) and right (Out2) built-in speaker, periodic pink noise at Master 0 dB, the Bose amplifier chain muted. Line = mean of three takes, band = mean ± s, s the sample standard deviation (n − 1). Headset mic 83 cm high, 66 and 67 cm from the Bose woofers; built-in mic ch 1. Zoom chart below each panel: 1 to 8 kHz.',
        );
        $panels = ['Headset mic' => self::HEADSET, 'Built-in mic' => self::INTERNAL];
        if (!$takes->has([...self::HEADSET, ...self::INTERNAL])) {
            return [...$section, 'note' => 'No notebook-headset-* and notebook-internal-* takes in these directories.'];
        }
        $front = $takes->takes[self::HEADSET[0]]['shots'];
        $result = \sprintf(
            'Headset mic: Out1 coherent from %s to %s, Out2 from %s to %s, both together from %s to %s.',
            $front[0]['transfer']['coherent']['from'],
            $front[0]['transfer']['coherent']['to'],
            $front[1]['transfer']['coherent']['from'],
            $front[1]['transfer']['coherent']['to'],
            $front[2]['transfer']['coherent']['from'],
            $front[2]['transfer']['coherent']['to'],
        );

        return [...$section, 'result' => $result, 'panels' => array_map(
            fn (string $mic, array $names): array => ['title' => $mic, 'svg' => Sections::meanBandChart($takes, $names)],
            array_keys($panels),
            array_values($panels),
        ), 'legend' => [
            Sections::key(SessionCharts::OUT1, 'Out1 (left), mean in dB of the takes'),
            Sections::key(SessionCharts::OUT1, 'Out1 ±1 SD band of the takes', 'range'),
            Sections::key(SessionCharts::OUT2, 'Out2 (right), mean in dB of the takes'),
            Sections::key(SessionCharts::OUT2, 'Out2 ±1 SD band of the takes', 'range'),
            Sections::key(SessionCharts::OUT1.SessionCharts::FADED, 'band outside the evaluated range', 'faded'),
            Sections::key(SessionCharts::MARK, 'evaluated range 1 to 8 kHz', 'dash'),
        ]];
    }
}
