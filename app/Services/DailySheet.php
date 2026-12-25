<?php

namespace App\Services;

use App\Enums\WorkType;
use App\Models\LeaveRequest;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * A day's sheet of all the groups together, laid out as the printed one: a name and a call-sign column for each shift
 * under its group's letter, then those on leave with the type of leave. The roster page, the shared sheet, its PDF and
 * the home page all show this one.
 */
class DailySheet
{
    public function __construct(
        private RosterSelection $selection,
        private Schedule $schedule,
    ) {}

    /**
     * The sheet of one day. Only published schedules are on it; with $editing it shows the newest version of each
     * roster instead, drafts included, so the page can change them.
     *
     * @return array<string, mixed> As {@see days()} gives each one.
     */
    public function build(CarbonImmutable $day, bool $editing = false): array
    {
        return $this->days($editing ? $this->selection->newest($day, $day) : $this->selection->published($day, $day))[0];
    }

    /**
     * The seven days from the given day.
     *
     * @return list<array<string, mixed>>
     */
    public function week(CarbonImmutable $from, bool $editing = false): array
    {
        $to = $from->addDays(6);

        return $this->days($editing ? $this->selection->newest($from, $to) : $this->selection->published($from, $to));
    }

    /**
     * A sheet for each date, from the versions on show on it. A cell's code is the call sign, or for someone away the
     * type of leave.
     *
     * @param  array<string, list<int>>  $versionIds  The versions on show, by date.
     * @return list<array{
     *     date: string, weekday: string, date_label: string, has_roster: bool,
     *     shifts: list<array{id: int, code: string, name: string, hours: string, groups: string, people: list<array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool}>, away: list<array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool}>}>,
     *     lines: list<list<array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool}|null>>,
     *     off: list<array{label: string, title: string, groups: string, people: list<array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool}>}>
     * }>
     */
    public function days(array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }

        $dates = array_keys($versionIds);
        $shifts = ShiftType::query()->where('is_active', true)->orderBy('starts_at')->get();
        $entries = $this->schedule->entries($versionIds)
            ->groupBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString());
        $leaves = $this->schedule->leaves(CarbonImmutable::parse(min($dates)), CarbonImmutable::parse(max($dates)))
            ->filter(fn (LeaveRequest $leave): bool => $leave->employee?->work_type === WorkType::Shift);

        return array_map(fn (string $date): array => $this->day(
            CarbonImmutable::parse($date),
            $entries->get($date, collect()),
            $leaves->filter(fn (LeaveRequest $leave, string $key): bool => str_ends_with($key, '|'.$date))->values(),
            $shifts,
            $versionIds[$date] !== [],
        ), $dates);
    }

    /**
     * The drafts that editing these days changes, waiting to be published.
     *
     * @return Collection<int, RosterVersion>
     */
    public function drafts(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return RosterVersion::query()
            ->whereKey(array_unique(array_merge(...array_values($this->selection->newest($from, $to)))))
            ->where('status', RosterVersion::STATUS_DRAFT)
            ->with('roster.group')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, RosterEntry>  $entries  The day's entries.
     * @param  Collection<int, LeaveRequest>  $leaves  The leaves of the shift staff that cover the day.
     * @param  Collection<int, ShiftType>  $shifts
     * @return array<string, mixed>
     */
    private function day(CarbonImmutable $day, Collection $entries, Collection $leaves, Collection $shifts, bool $hasRoster): array
    {
        $entries = $entries->sortBy([
            fn (RosterEntry $a, RosterEntry $b): int => ($a->callSign->sort_order ?? PHP_INT_MAX) <=> ($b->callSign->sort_order ?? PHP_INT_MAX),
            fn (RosterEntry $a, RosterEntry $b): int => $a->employee->full_name <=> $b->employee->full_name,
        ])->values();

        $columns = $shifts->map(function (ShiftType $shift) use ($entries): array {
            $planned = $entries->where('shift_type_id', $shift->getKey());

            return [
                'id' => $shift->getKey(),
                'code' => $shift->code,
                'name' => $shift->name,
                'hours' => substr((string) $shift->starts_at, 0, 5).' – '.substr((string) $shift->ends_at, 0, 5),
                'groups' => $this->letters($planned),
                'people' => $planned->filter->isOnShift()->map($this->cell(...))->values()->all(),
                'away' => $planned->reject->isOnShift()->map($this->cell(...))->values()->all(),
            ];
        })->values()->all();

        // Someone on leave with no shift that day has no column of their own, so they go where there is most room.
        $listed = $entries->whereNotNull('shift_type_id')->pluck('employee_id');
        $restingOnLeave = $entries->whereNull('shift_type_id')->filter->isOnLeave();
        $others = $restingOnLeave->map($this->cell(...))->concat(
            $leaves->reject(fn (LeaveRequest $leave): bool => $listed->contains($leave->employee_id)
                || $restingOnLeave->contains('employee_id', $leave->employee_id))
                ->map($this->leaveCell(...)),
        );

        foreach ($columns === [] ? [] : $others as $cell) {
            $counts = array_map(fn (array $column): int => count($column['away']), $columns);
            $columns[array_search(min($counts), $counts, true)]['away'][] = $cell;
        }

        return [
            'date' => $day->toDateString(),
            'weekday' => $day->locale('ar')->translatedFormat('l'),
            'date_label' => $day->format('j/n/Y'),
            'has_roster' => $hasRoster,
            'shifts' => $columns,
            'lines' => SheetLayout::sheet(array_column($columns, 'people'), array_column($columns, 'away')),
            'off' => $this->off($entries->whereNull('shift_type_id')->reject->isOnLeave()),
        ];
    }

    /**
     * Those with no shift that day, one column for each reason. Rest and the cycle's day off are always there, so
     * someone can be moved to them.
     *
     * @param  Collection<int, RosterEntry>  $entries
     * @return list<array<string, mixed>>
     */
    private function off(Collection $entries): array
    {
        $byLabel = $entries->groupBy(fn (RosterEntry $entry): string => $entry->stateLabel());

        return collect(['راحة', RosterEntry::CYCLE_DAY_OFF])
            ->merge($byLabel->keys())
            ->unique()
            ->map(fn (string $label): array => [
                'label' => $label,
                'title' => RosterEntry::offTitle($label),
                'groups' => $this->letters($byLabel->get($label, collect())),
                'people' => $byLabel->get($label, collect())->map($this->cell(...))->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * The letters of the groups on a shift. Someone covering from another group does not put their group's letter over
     * it, so only a group with at least half as many people as the largest one is named.
     *
     * @param  Collection<int, RosterEntry>  $entries
     */
    private function letters(Collection $entries): string
    {
        $counts = $entries->countBy(fn (RosterEntry $entry): string => $entry->version->roster->group->letter());

        return $counts->filter(fn (int $count): bool => $count * 2 >= $counts->max())->keys()->sort()->implode('، ');
    }

    /** @return array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool} */
    private function cell(RosterEntry $entry): array
    {
        return [
            'entry_id' => $entry->getKey(),
            'employee_id' => $entry->employee_id,
            'name' => $entry->employee->full_name,
            'code' => match (true) {
                $entry->isOnShift() => SheetLayout::callSignLabel($entry->callSign?->code),
                $entry->stateKey() === RosterEntry::STATUS_OFF => '',
                default => $entry->stateLabel(),
            },
            'group' => $entry->version->roster->group->letter(),
            'kind' => $entry->stateKey(),
            'cover' => $entry->status === RosterEntry::STATUS_COVER,
        ];
    }

    /** @return array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool} */
    private function leaveCell(LeaveRequest $leave): array
    {
        return [
            'entry_id' => null,
            'employee_id' => $leave->employee_id,
            'name' => $leave->employee->full_name,
            'code' => $leave->leaveType->label(),
            'group' => '',
            'kind' => RosterEntry::STATUS_LEAVE,
            'cover' => false,
        ];
    }
}
