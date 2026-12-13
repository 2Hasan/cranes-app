<?php

namespace App\Services;

use App\Models\RosterEntry;
use App\Models\RosterVersion;
use Carbon\CarbonImmutable;

/**
 * The roster as a grid: one row per employee, one column per day. Shared by the PDF and the Excel export.
 */
class RosterGrid
{
    /**
     * @return array{dates: list<string>, rows: list<array{name: string, number: string, cells: list<string>}>}
     */
    public function build(RosterVersion $version): array
    {
        $roster = $version->roster()->firstOrFail();

        $dates = [];

        for ($day = CarbonImmutable::instance($roster->period_start); $day->lte($roster->period_end); $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        $entries = RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->with(['employee', 'shiftType'])
            ->get()
            ->groupBy('employee_id');

        $rows = $entries
            ->map(function ($employeeEntries) use ($dates): array {
                $byDate = $employeeEntries->keyBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString());
                $first = $employeeEntries->first();

                return [
                    'name' => $first->employee->full_name,
                    'number' => $first->employee->employee_number,
                    'cells' => array_map(fn (string $date): string => $this->label($byDate->get($date)), $dates),
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();

        return ['dates' => $dates, 'rows' => $rows];
    }

    /**
     * The same roster with the entry id on each cell, for the editable grid on the roster page.
     *
     * @return array{dates: list<string>, rows: list<array{employee_id: int, name: string, cells: list<array{entry_id: int, date: string, label: string, status: string, working: bool}|null>}>}
     */
    public function interactive(RosterVersion $version): array
    {
        $roster = $version->roster()->firstOrFail();

        $dates = [];

        for ($day = CarbonImmutable::instance($roster->period_start); $day->lte($roster->period_end); $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        $entries = RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->with(['employee', 'shiftType'])
            ->get()
            ->groupBy('employee_id');

        $rows = $entries
            ->map(function ($employeeEntries) use ($dates): array {
                $byDate = $employeeEntries->keyBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString());
                $first = $employeeEntries->first();

                $cells = array_map(function (string $date) use ($byDate): ?array {
                    $entry = $byDate->get($date);

                    if ($entry === null) {
                        return null;
                    }

                    return [
                        'entry_id' => $entry->getKey(),
                        'date' => $date,
                        'label' => $this->label($entry),
                        'status' => $entry->status,
                        'working' => $entry->isWorking(),
                    ];
                }, $dates);

                return [
                    'employee_id' => $first->employee_id,
                    'name' => $first->employee->full_name,
                    'cells' => $cells,
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();

        return ['dates' => $dates, 'rows' => $rows];
    }

    private function label(?RosterEntry $entry): string
    {
        if ($entry === null) {
            return '';
        }

        if ($entry->status === RosterEntry::STATUS_LEAVE) {
            return 'إجازة';
        }

        if ($entry->status === RosterEntry::STATUS_ABSENT) {
            return 'غياب';
        }

        if ($entry->shift_type_id !== null) {
            return $entry->shiftType->name;
        }

        return $entry->off_label ?? 'راحة';
    }
}
