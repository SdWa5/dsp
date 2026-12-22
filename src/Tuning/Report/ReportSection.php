<?php

namespace App\Tuning\Report;

/**
 * One section of the session report: a chart as SVG or panels of charts with a caption naming its pass mark, or a
 * note when its takes are missing, and a legend of its marks that the page draws above the chart.
 *
 * A new section implements this and joins SessionReport::SECTIONS at the place it should appear on the page.
 */
interface ReportSection
{
    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{title: string, svg: string}>, verdict?: string}
     */
    public function build(SessionTakes $takes): array;
}
