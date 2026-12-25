<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Models\CallSignUsage;
use App\Models\CoverAssignment;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use Carbon\CarbonImmutable;

/**
 * The HR report: one row per active employee with the figures HR asks for. Shared by the screen and the Excel export.
 */
class HrReport
{
    public function __construct(private LeaveRequests $requests) {}

    /** @return list<array<string, string|int|float>> */
    public function rows(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $annual = LeaveType::query()->where('code', 'annual')->first();
        $versionIds = RosterVersion::currentIds();

        return Employee::query()
            ->where('status', EmployeeStatus::Active)
            ->with(['department', 'section'])
            ->orderBy('employee_number')
            ->get()
            ->map(function (Employee $employee) use ($from, $to, $annual, $versionIds): array {
                $group = $employee->groupOn($to);

                $shifts = RosterEntry::query()
                    ->whereIn('roster_version_id', $versionIds)
                    ->where('employee_id', $employee->getKey())
                    ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
                    ->where('status', RosterEntry::STATUS_SCHEDULED)
                    ->whereNotNull('shift_type_id')
                    ->count();

                $overtime = (float) CoverAssignment::query()
                    ->where('employee_id', $employee->getKey())
                    ->approved()
                    ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
                    ->sum('hours');

                $balance = $annual === null ? 0 : (int) LeaveLedgerEntry::query()
                    ->where('employee_id', $employee->getKey())
                    ->where('leave_type_id', $annual->getKey())
                    ->sum('amount');

                $leaveDays = LeaveRequest::query()
                    ->where('employee_id', $employee->getKey())
                    ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_TAKEN])
                    ->overlapping($from, $to)
                    ->with('employee')
                    ->get()
                    ->sum(fn (LeaveRequest $leave): int => $this->requests->daysWithin($leave, $from, $to));

                $callSign = CallSignUsage::query()
                    ->with('callSign')
                    ->where('employee_id', $employee->getKey())
                    ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
                    ->orderByDesc('work_date')
                    ->orderByDesc('id')
                    ->first();

                return [
                    'employee_number' => $employee->employee_number,
                    'full_name' => $employee->full_name,
                    'job_title' => (string) $employee->job_title,
                    'department' => (string) $employee->department?->name,
                    'section' => (string) $employee->section?->name,
                    'group' => (string) $group?->name,
                    'work_type' => $employee->work_type->getLabel(),
                    'call_sign' => (string) ($callSign?->callSign?->code ?? '—'),
                    'shifts' => $shifts,
                    'leave_days' => $leaveDays,
                    'overtime_hours' => round($overtime, 2),
                    'annual_balance' => $balance,
                ];
            })
            ->values()
            ->all();
    }
}
