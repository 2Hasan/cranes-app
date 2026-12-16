<?php

namespace App\Services;

use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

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

    /**
     * One day of the roster laid out as the daily sheet does: a name and a call-sign column for each active shift,
     * with the leaves and absences under the first shift. Each cell carries its entry id, so the page edits it by a click.
     *
     * @return array{date: string, group: string, shifts: list<string>, lines: list<list<array{entry_id: int, employee_id: int, name: string, code: string, status: string, cover: bool}|null>>}
     */
    public function day(RosterVersion $version, CarbonImmutable $date): array
    {
        return $this->week($version, $date, $date)[0];
    }

    /**
     * The days from one date to the other, each laid out as {@see day()} lays one out. One query covers all of them.
     *
     * @return list<array{date: string, group: string, shifts: list<string>, lines: list<list<array{entry_id: int, employee_id: int, name: string, code: string, status: string, cover: bool}|null>>}>
     */
    public function week(RosterVersion $version, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $roster = $version->roster()->with('group')->firstOrFail();

        $entriesByDate = RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->whereDate('work_date', '>=', $from->toDateString())
            ->whereDate('work_date', '<=', $to->toDateString())
            ->with(['employee', 'shiftType', 'callSign'])
            ->get()
            ->sortBy(fn (RosterEntry $entry): string => $entry->employee->full_name)
            ->groupBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString());

        $shifts = ShiftType::query()->where('is_active', true)->orderBy('starts_at')->get();
        $group = str_replace('المجموعة ', '', $roster->group->name);

        $days = [];

        for ($date = $from; $date->lte($to); $date = $date->addDay()) {
            $days[] = $this->sheetDay($date, $entriesByDate->get($date->toDateString(), collect()), $shifts, $group);
        }

        return $days;
    }

    /**
     * One day's sheet from its entries (sorted by name) and the active shifts.
     *
     * @param  Collection<int, RosterEntry>  $entries
     * @param  Collection<int, ShiftType>  $shifts
     * @return array{date: string, group: string, shifts: list<string>, lines: list<list<array{entry_id: int, employee_id: int, name: string, code: string, status: string, cover: bool}|null>>}
     */
    private function sheetDay(CarbonImmutable $date, Collection $entries, Collection $shifts, string $group): array
    {
        $columns = $shifts->map(fn (ShiftType $shift): array => $entries
            ->filter(fn (RosterEntry $entry): bool => (int) $entry->shift_type_id === $shift->getKey()
                && in_array($entry->status, [RosterEntry::STATUS_SCHEDULED, RosterEntry::STATUS_COVER], true))
            ->map(fn (RosterEntry $entry): array => $this->dayCell($entry))
            ->values()
            ->all())
            ->values()
            ->all();

        $leaves = $entries
            ->filter(fn (RosterEntry $entry): bool => in_array($entry->status, [RosterEntry::STATUS_LEAVE, RosterEntry::STATUS_ABSENT], true))
            ->map(fn (RosterEntry $entry): array => $this->dayCell($entry))
            ->values()
            ->all();

        return [
            'date' => $date->toDateString(),
            'group' => $group,
            'shifts' => $shifts->pluck('name')->values()->all(),
            'lines' => SheetLayout::lines($columns, $leaves),
        ];
    }

    /** @return array{entry_id: int, employee_id: int, name: string, code: string, status: string, cover: bool} */
    private function dayCell(RosterEntry $entry): array
    {
        return [
            'entry_id' => $entry->getKey(),
            'employee_id' => $entry->employee_id,
            'name' => $entry->employee->full_name,
            'code' => match ($entry->status) {
                RosterEntry::STATUS_LEAVE => 'إجازة',
                RosterEntry::STATUS_ABSENT => 'غياب',
                default => SheetLayout::callSignLabel($entry->callSign?->code),
            },
            'status' => $entry->status,
            'cover' => $entry->status === RosterEntry::STATUS_COVER,
        ];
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
