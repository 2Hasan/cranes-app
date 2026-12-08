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

    private function label(?RosterEntry $entry): string
    {
        if ($entry === null) {
            return '';
        }

        if ($entry->shift_type_id !== null) {
            return $entry->shiftType->name;
        }

        return $entry->off_label ?? 'راحة';
    }
}
