<?php

namespace App\Services;

use App\Models\CallSignUsage;
use App\Models\CoverAssignment;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PointClaim;
use App\Models\PointsLedgerEntry;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * One employee's report for a period: days and shifts, hours, leaves by kind, overtime and covers, call signs,
 * and points. The published version of each roster counts, as in the HR report.
 */
class EmployeeReport
{
    public function __construct(
        private LeaveRequests $requests,
        private Schedule $schedule,
    ) {}

    /** @return array<string, mixed> */
    public function build(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $employee->loadMissing(['department']);

        $entries = $this->entries($employee, $from, $to);
        $working = $entries->filter(fn (RosterEntry $entry): bool => $entry->isOnShift());

        $covers = CoverAssignment::query()
            ->where('employee_id', $employee->getKey())
            ->approved()
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->get();

        $leaves = LeaveRequest::query()
            ->with(['employee', 'leaveType'])
            ->where('employee_id', $employee->getKey())
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_TAKEN])
            ->overlapping($from, $to)
            ->orderBy('starts_on')
            ->get();
        $leaveDays = $leaves->mapWithKeys(fn (LeaveRequest $leave): array => [$leave->getKey() => $this->requests->daysWithin($leave, $from, $to)]);
        $daysOf = fn (callable $counts): int => (int) $leaves->filter($counts)->sum(fn (LeaveRequest $leave): int => $leaveDays[$leave->getKey()]);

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
                'annualDays' => $daysOf(fn (LeaveRequest $leave): bool => $leave->leaveType->code === 'annual'),
                'sickDays' => $daysOf(fn (LeaveRequest $leave): bool => $leave->leaveType->code === 'sick'),
                'otherLeaveDays' => $daysOf(fn (LeaveRequest $leave): bool => ! in_array($leave->leaveType->code, ['annual', 'sick'], true)),
                'hourlyLeaveHours' => round((float) $leaves->sum('hours'), 2),
                'pointsEarned' => $earned,
                'rewardsApproved' => $rewards->count(),
            ],
            'days' => $entries->map(fn (RosterEntry $entry): array => [
                'date' => $entry->work_date->toDateString(),
                'shift' => $entry->shiftType?->name ?? RosterEntry::offTitle($entry->off_label ?: '—'),
                'status' => $entry->leaveTaken()?->leaveType->label() ?? self::statusLabel($entry->status),
            ])->values()->all(),
            'leaves' => $leaves->map(fn (LeaveRequest $leave): array => [
                'type' => $leave->leaveType->name,
                'from' => $leave->starts_on->toDateString(),
                'to' => $leave->ends_on->toDateString(),
                'days' => (int) $leave->days,
                'hours' => $leave->hours !== null ? (float) $leave->hours : null,
                'status' => LeaveRequest::statusLabel($leave->status),
            ])->values()->all(),
            'callSigns' => $signs->map(fn (CallSignUsage $usage): array => [
                'date' => $usage->work_date->toDateString(),
                'code' => $usage->callSign?->code ?? '—',
            ])->values()->all(),
            'rewards' => $rewards->map(fn (PointClaim $claim): array => [
                'rule' => $claim->rule?->name ?? '—',
                'decided' => $claim->decided_at?->format('j/n/Y') ?? '—',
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

    /** @return Collection<int, RosterEntry> The employee's days on the published rosters, each with the leave that covers it. */
    private function entries(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $versionIds = RosterVersion::currentIds();
        $dates = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $dates[$day->toDateString()] = $versionIds;
        }

        return $this->schedule->entries($dates, $employee->getKey())
            ->sortBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString())
            ->values();
    }
}
