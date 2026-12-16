<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PointClaim;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What an employee sees in the portal. Every query is filtered by the employee given, so one employee
 * can never read another's schedule, leave, balances, points or rewards.
 */
class EmployeePortal
{
    public function __construct(
        private LeaveLedger $ledger,
        private PointsService $points,
    ) {}

    /**
     * @return array{
     *     upcoming: Collection<int, RosterEntry>,
     *     balances: array<string, int>,
     *     leaves: Collection<int, LeaveRequest>,
     *     points: array{balance: int, earned: int, redeemed: int},
     *     claims: Collection<int, PointClaim>
     * }
     */
    public function summary(Employee $employee, CarbonImmutable $today): array
    {
        $upcoming = RosterEntry::query()
            ->whereIn('roster_version_id', RosterVersion::currentIds())
            ->where('employee_id', $employee->getKey())
            ->whereIn('status', [RosterEntry::STATUS_SCHEDULED, RosterEntry::STATUS_COVER, RosterEntry::STATUS_LEAVE])
            ->whereBetween('work_date', [$today->toDateString(), $today->addDays(14)->toDateString()])
            ->with('shiftType')
            ->orderBy('starts_at')
            ->get();

        $balances = [];

        foreach (LeaveType::query()->where('has_balance', true)->get() as $type) {
            $balances[$type->name] = $this->ledger->balance($employee, $type);
        }

        return [
            'upcoming' => $upcoming,
            'balances' => $balances,
            'leaves' => LeaveRequest::query()
                ->where('employee_id', $employee->getKey())
                ->with('leaveType')
                ->latest('starts_on')
                ->limit(10)
                ->get(),
            'points' => [
                'balance' => $this->points->balance($employee),
                'earned' => $this->points->earned($employee),
                'redeemed' => $this->points->redeemed($employee),
            ],
            'claims' => PointClaim::query()
                ->where('employee_id', $employee->getKey())
                ->with('rule')
                ->latest('id')
                ->limit(10)
                ->get(),
        ];
    }
}
