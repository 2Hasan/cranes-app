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
 * A day's sheet of all the groups together, laid out as the printed one: for each shift the names, each with the letter
 * of its group and the call sign, then those on leave with the type of leave. The roster page, the shared sheet, its PDF and
 * the home page all show this one.
 */
class DailySheet
{
    public function __construct(
        private RosterSelection $selection,
        private Schedule $schedule,
        private DayNotes $notes,
    ) {}

    /**
     * The sheet of one day. Only published schedules are on it, without the extra shifts nobody is on that day; with
     * $editing it shows the newest version of each roster and every shift instead, so the page can change them.
     *
     * @return array<string, mixed> As {@see days()} gives each one.
     */
    public function build(CarbonImmutable $day, bool $editing = false): array
    {
        return $this->between($day, $day, $editing)[0];
    }

    /**
     * The sheet of each day from one day to another, as {@see build()} makes them. Without $withLeave the published
     * ones leave out those on leave.
     *
     * @return list<array<string, mixed>>
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to, bool $editing = false, bool $withLeave = true): array
    {
        return $editing
            ? $this->days($this->selection->newest($from, $to))
            : $this->days($this->selection->published($from, $to), withEmptyExtras: false, withLeave: $withLeave);
    }

    /**
     * A sheet for each date, from the versions on show on it. A cell's code is the call sign, or for someone away the
     * type of leave, its cut is what is written of a day off they gave up, and its note is their task that day.
     *
     * @param  array<string, list<int>>  $versionIds  The versions on show, by date.
     * @param  bool  $withEmptyExtras  Whether an extra shift has its column on a day nobody is on it.
     * @param  bool  $withLeave  Whether those on leave are on the sheet.
     * @return list<array{
     *     date: string, weekday: string, date_label: string, has_roster: bool,
     *     shifts: list<array{id: int, code: string, name: string, hours: string, groups: string, people: list<array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool, cut: ?string, note: ?string}>, away: list<array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool, cut: ?string, note: ?string}>}>,
     *     lines: list<list<array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool, cut: ?string, note: ?string}|null>>,
     *     off: list<array{label: string, groups: string, people: list<array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool, cut: ?string, note: ?string}>}>
     * }>
     */
    public function days(array $versionIds, bool $withEmptyExtras = true, bool $withLeave = true): array
    {
        if ($versionIds === []) {
            return [];
        }

        $dates = array_keys($versionIds);
        $shifts = ShiftType::query()->where('is_active', true)->orderBy('starts_at')->get();
        $entries = $this->schedule->entries($versionIds)
            ->reject(fn (RosterEntry $entry): bool => ! $withLeave && $entry->isOnLeave())
            ->groupBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString());
        $leaves = $this->schedule->leaves(CarbonImmutable::parse(min($dates)), CarbonImmutable::parse(max($dates)))
            ->filter(fn (LeaveRequest $leave): bool => $withLeave && $leave->employee?->work_type === WorkType::Shift);
        $notes = $this->notes->between(CarbonImmutable::parse(min($dates)), CarbonImmutable::parse(max($dates)));

        return array_map(function (string $date) use ($entries, $leaves, $shifts, $withEmptyExtras, $notes, $versionIds): array {
            $onDay = $entries->get($date, collect());

            return $this->day(
                CarbonImmutable::parse($date),
                $onDay,
                $leaves->filter(fn (LeaveRequest $leave, string $key): bool => str_ends_with($key, '|'.$date))->values(),
                $withEmptyExtras ? $shifts : $this->inUse($shifts, $onDay),
                $notes,
                $versionIds[$date] !== [],
            );
        }, $dates);
    }

    /**
     * The shifts of a day without the extra ones nobody is on. When there would be none left, all of them stay.
     *
     * @param  Collection<int, ShiftType>  $shifts
     * @param  Collection<int, RosterEntry>  $entries  The day's entries.
     * @return Collection<int, ShiftType>
     */
    private function inUse(Collection $shifts, Collection $entries): Collection
    {
        $inUse = $shifts->reject(fn (ShiftType $shift): bool => $shift->isExtra() && ! $entries->contains('shift_type_id', $shift->getKey()));

        return $inUse->isEmpty() ? $shifts : $inUse;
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
     * @param  Collection<string, string>  $notes  By employee and date, as Schedule::key() writes them.
     * @return array<string, mixed>
     */
    private function day(CarbonImmutable $day, Collection $entries, Collection $leaves, Collection $shifts, Collection $notes, bool $hasRoster): array
    {
        $noteOf = fn (int $employeeId): ?string => $notes->get(Schedule::key($employeeId, $day->toDateString()));
        $cell = fn (RosterEntry $entry): array => $this->cell($entry, $day, $noteOf($entry->employee_id));
        $entries = $entries->sortBy([
            fn (RosterEntry $a, RosterEntry $b): int => ($a->callSign->sort_order ?? PHP_INT_MAX) <=> ($b->callSign->sort_order ?? PHP_INT_MAX),
            fn (RosterEntry $a, RosterEntry $b): int => $a->employee->full_name <=> $b->employee->full_name,
        ])->values();

        $columns = $shifts->map(function (ShiftType $shift) use ($entries, $cell): array {
            $planned = $entries->where('shift_type_id', $shift->getKey());

            return [
                'id' => $shift->getKey(),
                'code' => $shift->code,
                'name' => $shift->name,
                'hours' => substr((string) $shift->starts_at, 0, 5).' – '.substr((string) $shift->ends_at, 0, 5),
                'groups' => $this->letters($planned),
                'people' => $planned->filter->isOnShift()->map($cell)->values()->all(),
                'away' => $planned->reject->isOnShift()->map($cell)->values()->all(),
            ];
        })->values()->all();

        // Someone on leave with no shift that day has no column of their own, so they go where there is most room.
        $listed = $entries->whereNotNull('shift_type_id')->pluck('employee_id');
        $restingOnLeave = $entries->whereNull('shift_type_id')->filter->isOnLeave();
        $others = $restingOnLeave->map($cell)->concat(
            $leaves->reject(fn (LeaveRequest $leave): bool => $listed->contains($leave->employee_id)
                || $restingOnLeave->contains('employee_id', $leave->employee_id))
                ->map(fn (LeaveRequest $leave): array => $this->leaveCell($leave, $day, $noteOf($leave->employee_id))),
        );

        foreach ($columns === [] ? [] : $others as $other) {
            $counts = array_map(fn (array $column): int => count($column['away']), $columns);
            $columns[array_search(min($counts), $counts, true)]['away'][] = $other;
        }

        return [
            'date' => $day->toDateString(),
            'weekday' => $day->locale('ar')->translatedFormat('l'),
            'date_label' => $day->format('j/n/Y'),
            'has_roster' => $hasRoster,
            'shifts' => $columns,
            'lines' => SheetLayout::sheet(array_column($columns, 'people'), array_column($columns, 'away')),
            'off' => $this->off($entries->whereNull('shift_type_id')->reject->isOnLeave(), $cell),
        ];
    }

    /**
     * Those with no shift that day, a box for each group under each reason. Rest and the cycle's day off are always
     * there, with an empty box when nobody is on them, so someone can be moved to them.
     *
     * @param  Collection<int, RosterEntry>  $entries
     * @param  callable(RosterEntry): array<string, mixed>  $cell
     * @return list<array<string, mixed>>
     */
    private function off(Collection $entries, callable $cell): array
    {
        $byLabel = $entries->groupBy(fn (RosterEntry $entry): string => $entry->stateLabel());

        return collect([RosterEntry::REST, RosterEntry::CYCLE_DAY_OFF])
            ->merge($byLabel->keys())
            ->unique()
            ->flatMap(fn (string $label): Collection => $byLabel->get($label, collect())
                ->groupBy(fn (RosterEntry $entry): string => $entry->version->roster->group->letter())
                ->sortKeys()
                ->whenEmpty(fn (): Collection => collect(['' => collect()]))
                ->map(fn (Collection $own, string $letter): array => [
                    'label' => $label,
                    'groups' => $letter,
                    'people' => $own->map($cell)->values()->all(),
                ])
                ->values())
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

    /** @return array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool, cut: ?string, note: ?string} */
    private function cell(RosterEntry $entry, CarbonImmutable $day, ?string $note): array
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
            // Someone covering is on another group's roster, and keeps the letter of their own.
            'group' => $entry->status === RosterEntry::STATUS_COVER
                ? $entry->employee->groupOn($day)?->letter() ?? ''
                : $entry->version->roster->group->letter(),
            'kind' => $entry->stateKey(),
            'cover' => $entry->status === RosterEntry::STATUS_COVER,
            'cut' => $entry->cutLabel(),
            'note' => $note,
        ];
    }

    /** @return array{entry_id: ?int, employee_id: int, name: string, code: string, group: string, kind: string, cover: bool, cut: ?string, note: ?string} */
    private function leaveCell(LeaveRequest $leave, CarbonImmutable $day, ?string $note): array
    {
        return [
            'entry_id' => null,
            'employee_id' => $leave->employee_id,
            'name' => $leave->employee->full_name,
            'code' => $leave->leaveType->label(),
            'group' => $leave->employee->groupOn($day)?->letter() ?? '',
            'kind' => RosterEntry::STATUS_LEAVE,
            'cover' => false,
            'cut' => null,
            'note' => $note,
        ];
    }
}
