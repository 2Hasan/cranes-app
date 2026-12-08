<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The leave calendar: who is on leave on each day of a month, and how many leave requests touch each month
 * of the year. A group's concurrent-leave limit is its own, or the default from the settings.
 */
class LeaveCalendar
{
    public function __construct(private WorkforceSettings $settings) {}

    /**
     * The month as a grid of whole weeks (Sunday first). Each day lists the people on leave that day.
     *
     * @return array{month: string, limit: ?int, days: list<array{date: string, inMonth: bool, count: int, people: list<string>, overLimit: bool}>}
     */
    public function month(CarbonImmutable $month, ?WorkGroup $group = null): array
    {
        $start = $month->startOfMonth();
        $gridStart = $start->startOfWeek(CarbonInterface::SUNDAY);
        $gridEnd = $start->endOfMonth()->endOfWeek(CarbonInterface::SATURDAY);

        $leaves = LeaveRequest::query()
            ->with(['employee', 'leaveType'])
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_TAKEN])
            ->overlapping($gridStart, $gridEnd)
            ->get();

        $limit = $group === null ? null : $this->limitFor($group);
        $days = [];

        for ($day = $gridStart; $day->lte($gridEnd); $day = $day->addDay()) {
            $people = $leaves
                ->filter(fn (LeaveRequest $leave): bool => $leave->starts_on->toDateString() <= $day->toDateString()
                    && $leave->ends_on->toDateString() >= $day->toDateString())
                ->filter(fn (LeaveRequest $leave): bool => $group === null || $this->inGroupOn($leave->employee, $day, $group))
                ->map(fn (LeaveRequest $leave): string => $leave->employee->full_name.' ('.$leave->leaveType->name.')')
                ->values()
                ->all();

            $days[] = [
                'date' => $day->toDateString(),
                'inMonth' => $day->month === $start->month,
                'count' => count($people),
                'people' => $people,
                'overLimit' => $limit !== null && count($people) > $limit,
            ];
        }

        return ['month' => $start->format('Y-m'), 'limit' => $limit, 'days' => $days];
    }

    /**
     * The leave requests that touch each month of the year.
     *
     * @return list<array{month: string, requests: int}>
     */
    public function year(int $year): array
    {
        $months = [];

        for ($monthNumber = 1; $monthNumber <= 12; $monthNumber++) {
            $start = CarbonImmutable::create($year, $monthNumber, 1)->startOfMonth();

            $months[] = [
                'month' => $start->format('Y-m'),
                'requests' => LeaveRequest::query()
                    ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_TAKEN])
                    ->overlapping($start, $start->endOfMonth())
                    ->count(),
            ];
        }

        return $months;
    }

    private function limitFor(WorkGroup $group): int
    {
        return $group->max_concurrent_leaves ?? (int) $this->settings->get('default_concurrent_leave_limit');
    }

    private function inGroupOn(Employee $employee, CarbonImmutable $day, WorkGroup $group): bool
    {
        return $employee->groupOn($day)?->getKey() === $group->getKey();
    }
}
