<?php

namespace App\Services;

use App\Models\CoverAssignment;
use App\Models\LeaveRequest;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The day's sheet for sharing: the three shifts with names, call signs and groups, then leave and cover.
 */
class DailySheet
{
    public function __construct(private WorkforceSettings $settings) {}

    /**
     * @return array{
     *     date: string, weekday: string, supervisor_label: string,
     *     shifts: list<array{name: string, group: string, people: list<array{name: string, call_sign: string, group: string, cover: bool}>}>,
     *     leaves: list<array{name: string, group: string, type: string}>,
     *     covers: list<array{name: string, group: string, shift: string}>,
     *     grid: list<list<array{name: string, code: string, cover: bool, leave: bool}|null>>
     * }
     */
    public function build(CarbonImmutable $day): array
    {
        $date = $day->toDateString();

        $entries = RosterEntry::query()
            ->whereDate('work_date', $date)
            ->whereIn('roster_version_id', $this->approvedVersionIds())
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
                        'name' => $entry->employee->full_name,
                        'call_sign' => $entry->callSign?->code ?? '—',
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

        $leaves = LeaveRequest::query()
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->overlapping($day, $day)
            ->with(['employee', 'leaveType'])
            ->get()
            ->map(fn (LeaveRequest $leave): array => [
                'name' => $leave->employee->full_name,
                'group' => '',
                'type' => $leave->leaveType->name,
            ])
            ->values()
            ->all();

        $covers = CoverAssignment::query()
            ->approved()
            ->whereDate('work_date', $date)
            ->with(['employee', 'group', 'shiftType'])
            ->get()
            ->map(fn (CoverAssignment $cover): array => [
                'name' => $cover->employee->full_name,
                'group' => $cover->group->name,
                'shift' => $cover->shiftType->name,
            ])
            ->values()
            ->all();

        return [
            'date' => $date,
            'weekday' => $day->locale('ar')->translatedFormat('l'),
            'supervisor_label' => (string) $this->settings->get('share_sheet_supervisor_label'),
            'shifts' => $shifts,
            'leaves' => $leaves,
            'covers' => $covers,
            'grid' => $this->grid($shifts, $leaves),
        ];
    }

    /**
     * The newest approved version of each roster is the schedule; older approved versions and drafts are not shared.
     *
     * @return list<int>
     */
    private function approvedVersionIds(): array
    {
        return RosterVersion::query()
            ->where('status', RosterVersion::STATUS_APPROVED)
            ->orderBy('version_no')
            ->get(['id', 'roster_id'])
            ->groupBy('roster_id')
            ->map(fn (Collection $versions): int => $versions->last()->getKey())
            ->values()
            ->all();
    }

    /**
     * Lays the people out as table lines: one cell per shift (null where that shift has no one left on the line).
     * Approved leaves go under the first shift, after its people.
     *
     * @param  list<array{name: string, group: string, people: list<array{name: string, call_sign: string, group: string, cover: bool}>}>  $shifts
     * @param  list<array{name: string, group: string, type: string}>  $leaves
     * @return list<list<array{name: string, code: string, cover: bool, leave: bool}|null>>
     */
    private function grid(array $shifts, array $leaves): array
    {
        $columns = array_map(fn (array $shift): array => array_map(
            fn (array $person): array => [
                'name' => $person['name'],
                'code' => $person['call_sign'],
                'cover' => $person['cover'],
                'leave' => false,
            ],
            $shift['people'],
        ), $shifts);

        if ($columns !== []) {
            foreach ($leaves as $leave) {
                $columns[0][] = ['name' => $leave['name'], 'code' => $leave['type'], 'cover' => false, 'leave' => true];
            }
        }

        $lineCount = max([0, ...array_map('count', $columns)]);

        $lines = [];

        for ($line = 0; $line < $lineCount; $line++) {
            $lines[] = array_map(fn (array $column): ?array => $column[$line] ?? null, $columns);
        }

        return $lines;
    }
}
