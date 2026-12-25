<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Leave for every employee in one report: days by kind, hourly leave hours and the number of requests in the period.
 */
class LeaveReport
{
    public function __construct(private LeaveRequests $requests) {}

    /**
     * @return array{headings: list<string>, rows: list<list<string|int|float>>}
     */
    public function build(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $leavesByEmployee = LeaveRequest::query()
            ->with(['employee', 'leaveType'])
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_TAKEN])
            ->overlapping($from, $to)
            ->get()
            // Only the days inside the period, so a leave across two months is not counted whole in both.
            ->each(fn (LeaveRequest $leave) => $leave->setAttribute('days', $this->requests->daysWithin($leave, $from, $to)))
            ->groupBy('employee_id');

        $rows = Employee::query()
            ->orderBy('full_name')
            ->get()
            ->map(function (Employee $employee) use ($leavesByEmployee): array {
                /** @var Collection<int, LeaveRequest> $leaves */
                $leaves = $leavesByEmployee->get($employee->getKey(), collect());

                $otherDays = $leaves
                    ->filter(fn (LeaveRequest $leave): bool => ! in_array($leave->leaveType->code, ['annual', 'sick', 'extra'], true)
                        && $leave->leaveType->unit !== 'hours')
                    ->sum('days');

                return [
                    (string) $employee->employee_number,
                    (string) $employee->full_name,
                    $this->daysOf($leaves, 'annual'),
                    $this->daysOf($leaves, 'sick'),
                    $this->daysOf($leaves, 'extra'),
                    (int) $otherDays,
                    round((float) $leaves->sum('hours'), 2),
                    $leaves->count(),
                ];
            })
            ->values()
            ->all();

        return [
            'headings' => ['الرقم الوظيفي', 'الاسم', 'سنوية (أيام)', 'مرضية (أيام)', 'إضافية (أيام)', 'بقية الإجازات (أيام)', 'بالساعات', 'عدد الطلبات'],
            'rows' => $rows,
        ];
    }

    /** @param  Collection<int, LeaveRequest>  $leaves */
    private function daysOf(Collection $leaves, string $code): int
    {
        return (int) $leaves->filter(fn (LeaveRequest $leave): bool => $leave->leaveType->code === $code)->sum('days');
    }
}
