<?php

namespace App\Services;

use App\Models\CoverAssignment;
use App\Models\LeaveRequest;
use App\Models\RosterEntry;
use App\Models\ShiftType;
use Carbon\CarbonImmutable;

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
     *     covers: list<array{name: string, group: string, shift: string}>
     * }
     */
    public function build(CarbonImmutable $day): array
    {
        $date = $day->toDateString();

        $entries = RosterEntry::query()
            ->whereDate('work_date', $date)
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
        ];
    }
}
