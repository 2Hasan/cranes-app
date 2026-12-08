<?php

namespace App\Services;

use App\Models\CallSignUsage;
use App\Models\CoverAssignment;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PointClaim;
use App\Models\PointsLedgerEntry;
use App\Models\RosterEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * One employee's report for a period: days and shifts, hours, leaves by kind, overtime and covers, call signs,
 * and points. Only the newest version of each roster counts, because older versions are history.
 */
class EmployeeReport
{
    /** @return array<string, mixed> */
    public function build(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $employee->loadMissing(['department']);

        $entries = $this->newestEntries($employee, $from, $to);
        $working = $entries->filter(fn (RosterEntry $entry): bool => $entry->shift_type_id !== null
            && in_array($entry->status, [RosterEntry::STATUS_SCHEDULED, RosterEntry::STATUS_COVER], true));

        $covers = CoverAssignment::query()
            ->where('employee_id', $employee->getKey())
            ->approved()
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->get();

        $leaves = LeaveRequest::query()
            ->with('leaveType')
            ->where('employee_id', $employee->getKey())
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_TAKEN])
            ->overlapping($from, $to)
            ->orderBy('starts_on')
            ->get();

        $earned = (int) PointsLedgerEntry::query()
            ->where('employee_id', $employee->getKey())
            ->where('kind', PointsLedgerEntry::KIND_EARN)
            ->where('status', PointsLedgerEntry::STATUS_APPROVED)
            ->whereBetween('operation_date', [$from->toDateString(), $to->toDateString()])
            ->sum('points');

        $rewards = PointClaim::query()
            ->with('rule')
            ->where('employee_id', $employee->getKey())
            ->where('status', PointClaim::STATUS_APPROVED)
            ->whereBetween('decided_at', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->get();

        $signs = CallSignUsage::query()
            ->with('callSign')
            ->where('employee_id', $employee->getKey())
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('work_date')
            ->get();

        return [
            'employee' => [
                'number' => (string) $employee->employee_number,
                'name' => (string) $employee->full_name,
                'job' => (string) $employee->job_title,
                'department' => (string) $employee->department?->name,
                'group' => (string) $employee->groupOn($to)?->name,
                'workType' => $employee->work_type->getLabel(),
            ],
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'summary' => [
                'workDays' => $working->map(fn (RosterEntry $entry): string => $entry->work_date->toDateString())->unique()->count(),
                'shifts' => $working->count(),
                'workHours' => round($working->sum(fn (RosterEntry $entry): int => $entry->shiftType?->durationMinutes() ?? 0) / 60, 2),
                'overtimeHours' => round((float) $covers->sum('hours'), 2),
                'covers' => $covers->count(),
                'annualDays' => $this->leaveDays($leaves, 'annual'),
                'sickDays' => $this->leaveDays($leaves, 'sick'),
                'otherLeaveDays' => $leaves->filter(fn (LeaveRequest $leave): bool => ! in_array($leave->leaveType->code, ['annual', 'sick'], true))->sum('days'),
                'hourlyLeaveHours' => round((float) $leaves->sum('hours'), 2),
                'pointsEarned' => $earned,
                'rewardsApproved' => $rewards->count(),
            ],
            'days' => $entries->map(fn (RosterEntry $entry): array => [
                'date' => $entry->work_date->toDateString(),
                'shift' => $entry->shiftType?->name ?? ($entry->off_label ?: '—'),
                'status' => self::statusLabel($entry->status),
            ])->values()->all(),
            'leaves' => $leaves->map(fn (LeaveRequest $leave): array => [
                'type' => $leave->leaveType->name,
                'from' => $leave->starts_on->toDateString(),
                'to' => $leave->ends_on->toDateString(),
                'days' => (int) $leave->days,
                'hours' => $leave->hours !== null ? (float) $leave->hours : null,
                'status' => $leave->status,
            ])->values()->all(),
            'callSigns' => $signs->map(fn (CallSignUsage $usage): array => [
                'date' => $usage->work_date->toDateString(),
                'code' => $usage->callSign?->code ?? '—',
            ])->values()->all(),
            'rewards' => $rewards->map(fn (PointClaim $claim): array => [
                'rule' => $claim->rule?->name ?? '—',
                'decided' => $claim->decided_at?->toDateString() ?? '—',
            ])->values()->all(),
        ];
    }

    /** The Arabic label of a roster entry's status, as the report shows it. */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            RosterEntry::STATUS_SCHEDULED => 'نوبة',
            RosterEntry::STATUS_OFF => 'راحة',
            RosterEntry::STATUS_LEAVE => 'إجازة',
            RosterEntry::STATUS_ABSENT => 'غياب',
            RosterEntry::STATUS_COVER => 'تغطية',
            default => $status,
        };
    }

    /**
     * Entries of the newest version of each roster that overlaps the period.
     *
     * @return Collection<int, RosterEntry>
     */
    private function newestEntries(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $entries = RosterEntry::query()
            ->with(['version', 'shiftType'])
            ->where('employee_id', $employee->getKey())
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('work_date')
            ->get();

        $newest = [];

        foreach ($entries as $entry) {
            $rosterId = $entry->version->roster_id;
            $newest[$rosterId] = max($newest[$rosterId] ?? 0, $entry->version->version_no);
        }

        return $entries
            ->filter(fn (RosterEntry $entry): bool => $entry->version->version_no === ($newest[$entry->version->roster_id] ?? null))
            ->values();
    }

    /** @param  Collection<int, LeaveRequest>  $leaves */
    private function leaveDays(Collection $leaves, string $code): int
    {
        return (int) $leaves
            ->filter(fn (LeaveRequest $leave): bool => $leave->leaveType->code === $code)
            ->sum('days');
    }
}
