<?php

namespace App\Services;

use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The roster as a grid: one row per employee, one column per day. Shared by the roster page, the PDF and the Excel
 * export. The roster page can show the other groups' versions beside its own, given by date.
 */
class RosterGrid
{
    /**
     * @return array{dates: list<string>, rows: list<array{name: string, number: string, cells: list<string>}>}
     */
    public function build(RosterVersion $version): array
    {
        $dates = $this->periodDates($version);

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
     * The same roster with the entry id on each cell, for the editable grid on the roster page. The rows are grouped,
     * and each group also gets one line saying what it does on each day.
     *
     * @param  array<string, list<int>>|null  $shownVersions  Version ids by date; null shows this version alone.
     * @return array{dates: list<string>, rows: list<array{employee_id: int, name: string, group: string, cells: list<array{entry_id: int, date: string, label: string, status: string, working: bool}|null>}>, summaries: array<string, list<string>>, groupNames: array<string, string>}
     */
    public function interactive(RosterVersion $version, ?array $shownVersions = null): array
    {
        $dates = $this->periodDates($version);

        $groups = $this->entries($version, $dates[0], $dates[count($dates) - 1], $shownVersions)
            ->groupBy(fn (RosterEntry $entry): string => $this->groupLetter($entry))
            ->sortKeys();

        $rows = [];
        $summaries = [];
        $groupNames = [];

        foreach ($groups as $letter => $groupEntries) {
            $groupNames[$letter] = $groupEntries->first()->version->roster->group->name;
            $summaries[$letter] = $this->summary($groupEntries, $dates);

            $groupRows = $groupEntries
                ->groupBy('employee_id')
                ->map(function (Collection $employeeEntries) use ($dates, $letter): array {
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
                        'group' => $letter,
                        'cells' => $cells,
                    ];
                })
                ->sortBy('name')
                ->values()
                ->all();

            $rows = [...$rows, ...$groupRows];
        }

        return ['dates' => $dates, 'rows' => $rows, 'summaries' => $summaries, 'groupNames' => $groupNames];
    }

    /**
     * One day of the roster laid out as the daily sheet does: a name and a call-sign column for each active shift,
     * with the leaves and absences under the first shift. Each cell carries its entry id, so the page edits it by a click.
     *
     * @param  array<string, list<int>>|null  $shownVersions  Version ids by date; null shows this version alone.
     * @return array{date: string, groups: list<string>, shifts: list<string>, lines: list<list<array{entry_id: int, employee_id: int, name: string, code: string, status: string, cover: bool}|null>>, rest: list<array{label: string, groups: string}>}
     */
    public function day(RosterVersion $version, CarbonImmutable $date, ?array $shownVersions = null): array
    {
        return $this->week($version, $date, $date, $shownVersions)[0];
    }

    /**
     * The days from one date to the other, each laid out as {@see day()} lays one out. One query covers all of them.
     *
     * @param  array<string, list<int>>|null  $shownVersions
     * @return list<array{date: string, groups: list<string>, shifts: list<string>, lines: list<list<array{entry_id: int, employee_id: int, name: string, code: string, status: string, cover: bool}|null>>, rest: list<array{label: string, groups: string}>}>
     */
    public function week(RosterVersion $version, CarbonImmutable $from, CarbonImmutable $to, ?array $shownVersions = null): array
    {
        $entriesByDate = $this->entries($version, $from->toDateString(), $to->toDateString(), $shownVersions)
            ->sortBy(fn (RosterEntry $entry): string => $entry->employee->full_name)
            ->groupBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString());

        $shifts = ShiftType::query()->where('is_active', true)->orderBy('starts_at')->get();

        $days = [];

        for ($date = $from; $date->lte($to); $date = $date->addDay()) {
            $days[] = $this->sheetDay($date, $entriesByDate->get($date->toDateString(), collect()), $shifts);
        }

        return $days;
    }

    /**
     * One day's sheet from its entries (sorted by name) and the active shifts. A shift is headed by the groups of the
     * people on it, and a group with nobody working that day is listed under its kind of rest.
     *
     * @param  Collection<int, RosterEntry>  $entries
     * @param  Collection<int, ShiftType>  $shifts
     * @return array{date: string, groups: list<string>, shifts: list<string>, lines: list<list<array{entry_id: int, employee_id: int, name: string, code: string, status: string, cover: bool}|null>>, rest: list<array{label: string, groups: string}>}
     */
    private function sheetDay(CarbonImmutable $date, Collection $entries, Collection $shifts): array
    {
        $onShift = $shifts->map(fn (ShiftType $shift): Collection => $entries
            ->filter(fn (RosterEntry $entry): bool => (int) $entry->shift_type_id === $shift->getKey()
                && in_array($entry->status, [RosterEntry::STATUS_SCHEDULED, RosterEntry::STATUS_COVER], true))
            ->values())
            ->values();

        $leaves = $entries
            ->filter(fn (RosterEntry $entry): bool => in_array($entry->status, [RosterEntry::STATUS_LEAVE, RosterEntry::STATUS_ABSENT], true))
            ->map(fn (RosterEntry $entry): array => $this->dayCell($entry))
            ->values()
            ->all();

        $columns = $onShift
            ->map(fn (Collection $people): array => $people->map(fn (RosterEntry $entry): array => $this->dayCell($entry))->all())
            ->all();

        return [
            'date' => $date->toDateString(),
            'groups' => $onShift
                ->map(fn (Collection $people): string => $this->letterList($people->map(fn (RosterEntry $entry): string => $this->groupLetter($entry))))
                ->all(),
            'shifts' => $shifts->pluck('name')->values()->all(),
            'lines' => SheetLayout::lines($columns, $leaves),
            'rest' => $this->resting($entries),
        ];
    }

    /**
     * The groups that are off the whole day, under the name their pattern gives that day.
     *
     * @param  Collection<int, RosterEntry>  $entries  One day's entries.
     * @return list<array{label: string, groups: string}>
     */
    private function resting(Collection $entries): array
    {
        $byLabel = [];

        foreach ($entries->groupBy(fn (RosterEntry $entry): string => $this->groupLetter($entry)) as $letter => $own) {
            if ($own->contains(fn (RosterEntry $entry): bool => $entry->status !== RosterEntry::STATUS_OFF)) {
                continue;
            }

            $label = $own->countBy(fn (RosterEntry $entry): string => $entry->off_label ?? 'راحة')->sortDesc()->keys()->first();
            $byLabel[$label][] = $letter;
        }

        return collect($byLabel)
            ->map(fn (array $letters, string $label): array => ['label' => $label, 'groups' => $this->letterList(collect($letters))])
            ->sortBy(fn (array $rest): int => $rest['label'] === 'راحة' ? 0 : 1)
            ->values()
            ->all();
    }

    /**
     * What a group does on each day: the state most of its people have, leaving out those away.
     *
     * @param  Collection<int, RosterEntry>  $entries  One group's entries.
     * @param  list<string>  $dates
     * @return list<string>
     */
    private function summary(Collection $entries, array $dates): array
    {
        $present = $entries
            ->reject(fn (RosterEntry $entry): bool => in_array($entry->status, [RosterEntry::STATUS_LEAVE, RosterEntry::STATUS_ABSENT], true))
            ->groupBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString());

        return array_map(
            fn (string $date): string => (string) $present->get($date, collect())
                ->countBy(fn (RosterEntry $entry): string => $this->label($entry))
                ->sortDesc()
                ->keys()
                ->first(),
            $dates,
        );
    }

    /** @return list<string> */
    private function periodDates(RosterVersion $version): array
    {
        $roster = $version->roster()->firstOrFail();
        $dates = [];

        for ($day = CarbonImmutable::instance($roster->period_start); $day->lte($roster->period_end); $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /**
     * The entries on show between two dates: this version's, or those of the versions listed for each date.
     *
     * @param  array<string, list<int>>|null  $shownVersions
     * @return Collection<int, RosterEntry>
     */
    private function entries(RosterVersion $version, string $from, string $to, ?array $shownVersions): Collection
    {
        $versionIds = $shownVersions === null
            ? [$version->getKey()]
            : array_values(array_unique(array_merge(...array_values($shownVersions))));

        return RosterEntry::query()
            ->whereIn('roster_version_id', $versionIds)
            ->whereDate('work_date', '>=', $from)
            ->whereDate('work_date', '<=', $to)
            ->with(['employee', 'shiftType', 'callSign', 'version.roster.group'])
            ->get()
            ->filter(fn (RosterEntry $entry): bool => $shownVersions === null
                || in_array((int) $entry->roster_version_id, $shownVersions[$entry->work_date->toDateString()] ?? [], true));
    }

    private function groupLetter(RosterEntry $entry): string
    {
        return str_replace('المجموعة ', '', $entry->version->roster->group->name);
    }

    /** @param  Collection<int, string>  $letters */
    private function letterList(Collection $letters): string
    {
        return $letters->unique()->sort()->implode('، ');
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
