<?php

namespace App\Services;

use App\Models\LeaveRequest;
use App\Models\RosterEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The schedule as people read it: the entries of the versions on show, with the approved leaves laid over them. Every
 * sheet, grid, export and the employee portal read it here, so a leave and its type look the same everywhere.
 */
class Schedule
{
    /**
     * Each entry carries the leave that covers its day, as the relation «leave». Someone who works in one group that
     * day is not also listed as off in another.
     *
     * @param  array<string, list<int>>  $versionIds  The versions on show, by date.
     * @return Collection<int, RosterEntry>
     */
    public function entries(array $versionIds, ?int $employeeId = null): Collection
    {
        if ($versionIds === []) {
            return collect();
        }

        $dates = array_keys($versionIds);
        $from = CarbonImmutable::parse(min($dates));
        $to = CarbonImmutable::parse(max($dates));
        $leaves = $this->leaves($from, $to);

        $entries = RosterEntry::query()
            ->whereIn('roster_version_id', array_unique(array_merge(...array_values($versionIds))))
            ->whereDate('work_date', '>=', $from->toDateString())
            ->whereDate('work_date', '<=', $to->toDateString())
            ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
            ->with(['employee', 'shiftType', 'callSign', 'version.roster.group'])
            ->get()
            ->filter(fn (RosterEntry $entry): bool => in_array((int) $entry->roster_version_id, $versionIds[$entry->work_date->toDateString()] ?? [], true))
            ->each(fn (RosterEntry $entry) => $entry->setRelation('leave', $this->leaveOn($entry, $leaves)));

        $working = $entries
            ->filter(fn (RosterEntry $entry): bool => $entry->isOnShift())
            ->mapWithKeys(fn (RosterEntry $entry): array => [self::key($entry->employee_id, $entry->work_date->toDateString()) => true]);

        return $entries
            ->reject(fn (RosterEntry $entry): bool => $entry->status === RosterEntry::STATUS_OFF
                && $working->has(self::key($entry->employee_id, $entry->work_date->toDateString())))
            ->values();
    }

    /**
     * The approved leaves between two dates, one for each employee and day, keyed as key() writes them.
     *
     * @return Collection<string, LeaveRequest>
     */
    public function leaves(CarbonImmutable $from, CarbonImmutable $to, ?int $employeeId = null): Collection
    {
        $byDay = collect();

        LeaveRequest::query()
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_TAKEN])
            ->overlapping($from, $to)
            ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
            ->with(['employee', 'leaveType'])
            ->orderBy('id')
            ->get()
            ->each(function (LeaveRequest $leave) use ($byDay, $from, $to): void {
                $last = CarbonImmutable::instance($leave->ends_on)->min($to);

                for ($day = CarbonImmutable::instance($leave->starts_on)->max($from); $day->lte($last); $day = $day->addDay()) {
                    $byDay->put(self::key($leave->employee_id, $day->toDateString()), $leave);
                }
            });

        return $byDay;
    }

    /** One entry with the leave that covers its day, as entries() gives each of them. */
    public function withLeave(RosterEntry $entry): RosterEntry
    {
        $day = CarbonImmutable::instance($entry->work_date);

        return $entry->setRelation('leave', $this->leaveOn($entry, $this->leaves($day, $day, $entry->employee_id)));
    }

    public static function key(int $employeeId, string $date): string
    {
        return $employeeId.'|'.$date;
    }

    /**
     * The leave an entry gives way to. Someone put on a shift after their leave was approved does work it, so a shift
     * gives way only to a leave approved after the schedule was.
     *
     * @param  Collection<string, LeaveRequest>  $leaves
     */
    private function leaveOn(RosterEntry $entry, Collection $leaves): ?LeaveRequest
    {
        $leave = $leaves->get(self::key($entry->employee_id, $entry->work_date->toDateString()));

        if ($leave === null || ! $entry->isWorking()) {
            return $leave;
        }

        $published = $entry->version->approved_at;

        return $published !== null && $leave->decided_at?->gt($published) ? $leave : null;
    }
}
