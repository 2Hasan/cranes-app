<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PointClaim;
use App\Models\RosterEntry;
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
        private Schedule $schedule,
        private RosterSelection $selection,
    ) {}

    /**
     * @return array{
     *     schedule: list<array{date: string, weekday: string, label: string, kind: string, time: ?string, call_sign: ?string, cover: bool}>,
     *     balances: array<string, int>,
     *     leaves: Collection<int, LeaveRequest>,
     *     points: array{balance: int, earned: int, redeemed: int},
     *     claims: Collection<int, PointClaim>
     * }
     */
    public function summary(Employee $employee, CarbonImmutable $today): array
    {
        $balances = [];

        foreach (LeaveType::query()->where('has_balance', true)->get() as $type) {
            $balances[$type->name] = $this->ledger->balance($employee, $type);
        }

        return [
            'schedule' => $this->schedule($employee, $today),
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

    /**
     * The next two weeks as published: each day's shift, day off or leave. A schedule still being made is not shown.
     *
     * @return list<array{date: string, weekday: string, label: string, kind: string, time: ?string, call_sign: ?string, cover: bool}>
     */
    private function schedule(Employee $employee, CarbonImmutable $today): array
    {
        $to = $today->addDays(14);
        $entries = $this->schedule->entries($this->selection->published($today, $to), $employee->getKey())
            ->sortByDesc(fn (RosterEntry $entry): bool => $entry->isOnShift())
            ->groupBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString());
        $leaves = $this->schedule->leaves($today, $to, $employee->getKey());
        $days = [];

        for ($day = $today; $day->lte($to); $day = $day->addDay()) {
            $date = $day->toDateString();
            $weekday = $day->locale('ar')->translatedFormat('l');

            foreach ($entries->get($date, collect()) as $entry) {
                $days[] = [
                    'date' => $date,
                    'weekday' => $weekday,
                    'label' => $entry->stateTitle(),
                    'kind' => $entry->stateKey(),
                    'time' => $entry->isOnShift() ? $entry->starts_at->format('H:i').' – '.$entry->ends_at->format('H:i') : null,
                    'call_sign' => $entry->isOnShift() && $entry->callSign !== null ? SheetLayout::callSignLabel($entry->callSign->code) : null,
                    'cover' => $entry->status === RosterEntry::STATUS_COVER,
                ];
            }

            $leave = $leaves->get(Schedule::key($employee->getKey(), $date));

            if (! $entries->has($date) && $leave !== null) {
                $days[] = [
                    'date' => $date,
                    'weekday' => $weekday,
                    'label' => $leave->leaveType->label(),
                    'kind' => RosterEntry::STATUS_LEAVE,
                    'time' => null,
                    'call_sign' => null,
                    'cover' => false,
                ];
            }
        }

        return $days;
    }
}
