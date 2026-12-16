<?php

namespace App\Services;

use App\Models\LeaveRequest;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The day's sheet for sharing: the three shifts with names, call signs and groups, then the leave under the first shift.
 */
class DailySheet
{
    /**
     * The sheet of one day. Only published schedules are on it; with $editing it shows the newest version of each
     * roster instead, drafts included, so the page can change them.
     *
     * @return array{
     *     date: string, weekday: string,
     *     shifts: list<array{name: string, group: string, people: list<array{entry_id: int, name: string, call_sign: string, group: string, cover: bool}>}>,
     *     leaves: list<array{entry_id: ?int, name: string, group: string, type: string}>,
     *     grid: list<list<array{entry_id: ?int, name: string, code: string, cover: bool, leave: bool}|null>>
     * }
     */
    public function build(CarbonImmutable $day, bool $editing = false): array
    {
        $date = $day->toDateString();
        $versionIds = $editing ? $this->newestVersionIds($day) : RosterVersion::publishedIds();

        $entries = RosterEntry::query()
            ->whereDate('work_date', $date)
            ->whereIn('roster_version_id', $versionIds)
            ->whereIn('status', [RosterEntry::STATUS_SCHEDULED, RosterEntry::STATUS_COVER])
            ->whereNotNull('shift_type_id')
            ->with(['employee', 'shiftType', 'callSign', 'version.roster.group'])
            ->get();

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
                    'name' => $shift->name,
                    'group' => $people->pluck('group')->unique()->implode('، '),
                    'people' => $people->all(),
                ];
            })
            ->values()
            ->all();

        $leaveEntryIds = RosterEntry::query()
            ->whereDate('work_date', $date)
            ->whereIn('roster_version_id', $versionIds)
            ->where('status', RosterEntry::STATUS_LEAVE)
            ->pluck('id', 'employee_id');

        $leaves = LeaveRequest::query()
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->overlapping($day, $day)
            ->with(['employee', 'leaveType'])
            ->get()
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
            'grid' => $this->grid($shifts, $leaves),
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
        $versionIds = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $versionIds = [...$versionIds, ...$this->newestVersionIds($day)];
        }

        return RosterVersion::query()
            ->whereKey(array_unique($versionIds))
            ->where('status', RosterVersion::STATUS_DRAFT)
            ->with('roster.group')
            ->orderBy('id')
            ->get();
    }

    /**
     * The newest version of each roster that covers the day. A group with a published roster for the day is edited
     * there, and its other drafts for the same day are left out; a group with none is edited in its newest draft.
     *
     * @return list<int>
     */
    private function newestVersionIds(CarbonImmutable $day): array
    {
        $isPublished = fn (Roster $roster): bool => $roster->versions
            ->contains(fn (RosterVersion $version): bool => $version->isApproved());

        return Roster::query()
            ->whereDate('period_start', '<=', $day->toDateString())
            ->whereDate('period_end', '>=', $day->toDateString())
            ->whereHas('versions')
            ->with('versions')
            ->orderBy('id')
            ->get()
            ->groupBy('work_group_id')
            ->flatMap(fn (Collection $rosters): Collection => $rosters->contains($isPublished)
                ? $rosters->filter($isPublished)
                : $rosters->take(-1))
            ->map(fn (Roster $roster): int => $roster->versions->sortBy('version_no')->last()->getKey())
            ->values()
            ->all();
    }

    /**
     * Lays the people out as table lines: one cell per shift (null where that shift has no one left on the line).
     * Approved leaves go under the first shift, after its people.
     *
     * @param  list<array{name: string, group: string, people: list<array{entry_id: int, name: string, call_sign: string, group: string, cover: bool}>}>  $shifts
     * @param  list<array{entry_id: ?int, name: string, group: string, type: string}>  $leaves
     * @return list<list<array{entry_id: ?int, name: string, code: string, cover: bool, leave: bool}|null>>
     */
    private function grid(array $shifts, array $leaves): array
    {
        $columns = array_map(fn (array $shift): array => array_map(
            fn (array $person): array => [
                'entry_id' => $person['entry_id'],
                'name' => $person['name'],
                'code' => $person['call_sign'],
                'cover' => $person['cover'],
                'leave' => false,
            ],
            $shift['people'],
        ), $shifts);

        $leaveCells = array_map(fn (array $leave): array => [
            'entry_id' => $leave['entry_id'],
            'name' => $leave['name'],
            'code' => 'إجازة',
            'cover' => false,
            'leave' => true,
        ], $leaves);

        return SheetLayout::lines($columns, $leaveCells);
    }
}
