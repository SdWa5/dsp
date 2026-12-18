<?php

namespace App\Tuning\Report\Hall;

/**
 * One section of the hall page, with the same keys as a ReportSection of the home page, so one template draws both.
 */
interface HallSection
{
    /**
     * @return array{id: string, title: string, result: string|null, read: string, method: string, svg: string|null, note: string|null, list: list<string>, legend: list<array{color: string, label: string, kind: string}>, panels?: list<array{id?: string, title: string, svg: string, read?: string, legend?: list<array{color: string, label: string, kind: string}>, table?: array{head: list<string>, rows: list<list<string>>}}>, table?: array{head: list<string>, rows: list<list<string>>}, takes?: list<string>, about?: string}
     */
    public function build(HallTakes $takes): array;

    /**
     * Whether the section draws this take, so that HallReport can gather the takes no section draws.
     */
    public function claims(string $name): bool;
}
