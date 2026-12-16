<?php

namespace App\Services;

use App\Models\LeaveRequest;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The day's sheet for sharing: the three shifts with names, call signs and groups, then those on rest and on leave.
 */
class DailySheet
{
    public function __construct(private RosterSelection $selection) {}

    /**
     * The sheet of one day. Only published schedules are on it; with $editing it shows the newest version of each
     * roster instead, drafts included, so the page can change them.
     *
     * @return array{
     *     date: string, weekday: string,
     *     shifts: list<array{id: int, name: string, group: string, people: list<array{entry_id: int, name: string, call_sign: string, group: string, cover: bool}>}>,
     *     leaves: list<array{entry_id: ?int, name: string, group: string, type: string}>,
     *     grid: list<list<array{entry_id: int, name: string, code: string, cover: bool, leave: bool}|null>>,
     *     away: list<array{label: string, groups: string, people: list<array{entry_id: ?int, name: string, code: string, cover: bool, leave: bool}>}>
     * }
     */
    public function build(CarbonImmutable $day, bool $editing = false): array
    {
        $date = $day->toDateString();
        $versionIds = $editing ? $this->selection->newest($day, $day)[$date] : RosterVersion::publishedIds();

        $onDay = RosterEntry::query()
            ->whereDate('work_date', $date)
            ->whereIn('roster_version_id', $versionIds)
            ->with(['employee', 'shiftType', 'callSign', 'version.roster.group'])
            ->get();

        $entries = $onDay->filter(fn (RosterEntry $entry): bool => $entry->isWorking());

        $shifts = ShiftType::query()
            ->where('is_active', true)
            ->orderBy('starts_at')
            ->get()
            ->map(function (ShiftType $shift) use ($entries): array {
                $people = $entries
                    ->where('shift_type_id', $shift->getKey())
                    ->map(fn (RosterEntry $entry): array => [
                        'entry_id' => $entry->getKey(),
                        'name' => $entry->employee->full_name,
                        'call_sign' => SheetLayout::callSignLabel($entry->callSign?->code),
                        'group' => $entry->version->roster->group->name,
                        'cover' => $entry->status === RosterEntry::STATUS_COVER,
                    ])
                    ->values();

                return [
                    'id' => $shift->getKey(),
                    'name' => $shift->name,
                    'group' => $people->pluck('group')->unique()->implode('، '),
                    'people' => $people->all(),
                ];
            })
            ->values()
            ->all();

        $leaveEntryIds = $onDay->where('status', RosterEntry::STATUS_LEAVE)->pluck('id', 'employee_id');

        $requests = LeaveRequest::query()
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_TAKEN])
            ->overlapping($day, $day)
            ->with(['employee', 'leaveType'])
            ->get();

        $leaves = $requests
            ->map(fn (LeaveRequest $leave): array => [
                'entry_id' => $leaveEntryIds->get($leave->employee_id),
                'name' => $leave->employee->full_name,
                'group' => '',
                'type' => $leave->leaveType->name,
            ])
            ->values()
            ->all();

        return [
            'date' => $date,
            'weekday' => $day->locale('ar')->translatedFormat('l'),
            'shifts' => $shifts,
            'leaves' => $leaves,
            'grid' => $this->grid($shifts),
            'away' => $this->away($onDay, $leaves, $requests->pluck('employee_id')),
        ];
    }

    /**
     * The seven days from the given day, each built as build() builds one.
     *
     * @return list<array<string, mixed>>
     */
    public function week(CarbonImmutable $from, bool $editing = false): array
    {
        return array_map(fn (int $offset): array => $this->build($from->addDays($offset), $editing), range(0, 6));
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
     * Lays the people on shifts out as table lines: one cell per shift, null where that shift has no one left on the line.
     *
     * @param  list<array{id: int, name: string, group: string, people: list<array{entry_id: int, name: string, call_sign: string, group: string, cover: bool}>}>  $shifts
     * @return list<list<array{entry_id: int, name: string, code: string, cover: bool, leave: bool}|null>>
     */
    private function grid(array $shifts): array
    {
        return SheetLayout::lines(array_map(fn (array $shift): array => array_map(
            fn (array $person): array => [
                'entry_id' => $person['entry_id'],
                'name' => $person['name'],
                'code' => $person['call_sign'],
                'cover' => $person['cover'],
                'leave' => false,
            ],
            $shift['people'],
        ), $shifts));
    }

    /**
     * Those not on a shift, one column for each reason. Rest and leave are always there, so someone can be moved to
     * them. Someone on an approved leave is listed once, as on leave.
     *
     * @param  Collection<int, RosterEntry>  $onDay  The day's entries.
     * @param  list<array{entry_id: ?int, name: string, group: string, type: string}>  $leaves
     * @param  Collection<int, int>  $onLeave  Employee ids with an approved leave that day.
     * @return list<array{label: string, groups: string, people: list<array{entry_id: ?int, name: string, code: string, cover: bool, leave: bool}>}>
     */
    private function away(Collection $onDay, array $leaves, Collection $onLeave): array
    {
        $byLabel = $onDay
            ->whereIn('status', [RosterEntry::STATUS_OFF, RosterEntry::STATUS_ABSENT])
            ->reject(fn (RosterEntry $entry): bool => $onLeave->contains($entry->employee_id))
            ->sortBy(fn (RosterEntry $entry): string => $entry->employee->full_name)
            ->groupBy(fn (RosterEntry $entry): string => $entry->status === RosterEntry::STATUS_ABSENT ? 'غياب' : ($entry->off_label ?? 'راحة'));

        return collect(['راحة', 'إجازة'])
            ->merge($byLabel->keys())
            ->unique()
            ->sortBy(fn (string $label): int => $label === 'غياب' ? 1 : 0)
            ->map(function (string $label) use ($byLabel, $leaves): array {
                $own = $byLabel->get($label, collect());

                $people = $own->map(fn (RosterEntry $entry): array => [
                    'entry_id' => $entry->getKey(),
                    'name' => $entry->employee->full_name,
                    'code' => '',
                    'cover' => false,
                    'leave' => false,
                ])->values()->all();

                if ($label === 'إجازة') {
                    $people = [...$people, ...array_map(fn (array $leave): array => [
                        'entry_id' => $leave['entry_id'],
                        'name' => $leave['name'],
                        'code' => 'معتمدة',
                        'cover' => false,
                        'leave' => true,
                    ], $leaves)];
                }

                return [
                    'label' => $label,
                    'groups' => $own->map(fn (RosterEntry $entry): string => str_replace('المجموعة ', '', $entry->version->roster->group->name))
                        ->unique()->sort()->implode('، '),
                    'people' => $people,
                ];
            })
            ->values()
            ->all();
    }
}
