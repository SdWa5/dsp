<?php

namespace App\Tuning\Report;

use App\Tuning\SessionCharts;

/**
 * Speaker and mic matrix: Bose, notebook and all four speakers per mic.
 */
final class SpeakerMicMatrixSection implements ReportSection
{
    /**
     * The speaker and mic matrix of 2026-12-10: per mic, per speaker set, the takes averaged into one line.
     */
    private const MATRIX = [
        'Headset mic' => [
            'Bose' => ['bose-headset-1', 'bose-headset-2', 'bose-headset-3'],
            'Notebook' => NotebookSpeakersSection::HEADSET,
            'All' => ['all-headset-1', 'all-headset-2', 'all-headset-3'],
        ],
        'Built-in mic' => [
            'Bose' => ['bose-internal-1', 'bose-internal-2', 'bose-internal-3'],
            'Notebook' => NotebookSpeakersSection::INTERNAL,
            'All' => ['all-internal-1', 'all-internal-2', 'all-internal-3'],
        ],
    ];

    /**
     * The Bose pair, the notebook speakers and all four together, heard by the headset and the built-in mic: one
     * panel per mic, one line per speaker set, the Out1+Out2 shot averaged over the takes of a set.
     *
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>}
     */
    public function build(SessionTakes $takes): array
    {
        $section = Sections::section(
            'speaker-mic-matrix',
            'Speaker and mic matrix',
            'Per mic, the Bose alone, the notebook speakers alone and all four together, both channels playing. Compare levels within one panel only: the two mics run at different gains.',
            '1/12-octave smoothed |H| of the Out1+Out2 shot at Master 0 dB, mean over the takes of a set with a ±1 SD band, zoom on 1 to 8 kHz below. Headset mic 83 cm high, 66 and 67 cm from the Bose woofers; built-in mic ch 1. Bose: bose-headset-1 to 3 and bose-internal-1 to 3; notebook: notebook-headset-1 to 3 and notebook-internal-1 to 3; all: all-headset-1 to 3 and all-internal-1 to 3.',
        );
        $names = array_merge(...array_merge(...array_map(array_values(...), array_values(self::MATRIX))));
        if (!$takes->has($names)) {
            return [...$section, 'note' => 'No matrix takes in these directories.'];
        }
        $colors = ['Bose' => SessionCharts::OUT1, 'Notebook' => SessionCharts::OUT2, 'All' => SessionCharts::MARK];
        $panels = $gains = [];
        foreach (self::MATRIX as $mic => $sets) {
            $means = $series = [];
            foreach ($sets as $set => $setNames) {
                $means[$set] = $takes->sumMean($setNames);
                $series[] = [$setNames, 2, $colors[$set]];
            }
            $gains[] = ($means['All'] ?? throw new \LogicException('MATRIX lacks an All set.')) - ($means['Bose'] ?? throw new \LogicException('MATRIX lacks a Bose set.'));
            $panels[] = ['title' => $mic, 'svg' => Sections::bandChart($takes, $series)];
        }
        $result = \sprintf(
            'All speakers over the Bose alone at 1 to 4 kHz: headset mic %s dB, built-in mic %s dB.',
            Sections::signed($gains[0]),
            Sections::signed($gains[1]),
        );

        return [...$section, 'result' => $result, 'panels' => $panels, 'legend' => [
            Sections::key(SessionCharts::OUT1, 'Bose 301 pair'),
            Sections::key(SessionCharts::OUT2, 'Notebook speakers'),
            Sections::key(SessionCharts::MARK, 'All four together'),
        ]];
    }
}
