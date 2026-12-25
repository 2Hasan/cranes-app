<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * An employee's leave in detail: what was added to each balance, what was taken from it and what is left, the leave
 * of the year by type, and every change of the balance with its reason.
 */
class LeaveStatement
{
    private const MOVEMENTS = 30;

    private const REQUESTS = 20;

    public function __construct(
        private LeaveLedger $ledger,
        private LeaveRequests $requests,
    ) {}

    /**
     * @return array{
     *     year: int,
     *     balances: list<array{type: string, added: int, deducted: int, remaining: int}>,
     *     taken: list<array{type: string, length: string}>,
     *     movements: list<array{date: string, type: string, amount: int, reason: string}>,
     *     requests: Collection<int, LeaveRequest>
     * }
     */
    public function build(Employee $employee, CarbonImmutable $today): array
    {
        $employee->load(['leaveRequests' => fn (HasMany $leaves) => $this->ofYear($leaves, $today)]);

        return [
            'year' => $this->ledger->leaveYear($today),
            'balances' => $this->balances($employee),
            'taken' => $this->taken($employee, $today),
            'movements' => $employee->leaveLedger()
                ->with('leaveType')
                ->latest('id')
                ->limit(self::MOVEMENTS)
                ->get()
                ->map(fn (LeaveLedgerEntry $entry): array => [
                    'date' => $entry->entry_date->format('j/n/Y'),
                    'type' => $entry->leaveType->name,
                    'amount' => $entry->amount,
                    'reason' => (string) $entry->reason,
                ])
                ->all(),
            'requests' => LeaveRequest::query()
                ->where('employee_id', $employee->getKey())
                ->with('leaveType')
                ->latest('starts_on')
                ->limit(self::REQUESTS)
                ->get(),
        ];
    }

    /** Limits an employee's leave to what was approved in the leave year of a day, as taken() counts it. */
    public function ofYear(HasMany $leaves, CarbonImmutable $day): void
    {
        [$from, $to] = $this->ledger->leaveYearPeriod($this->ledger->leaveYear($day));

        $leaves->with('leaveType')
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_TAKEN])
            ->overlapping($from, $to);
    }

    /**
     * The approved leave of the year by type, the longest first. The employee's leave is loaded with ofYear().
     *
     * @return list<array{type: string, length: string}>
     */
    public function taken(Employee $employee, CarbonImmutable $day): array
    {
        [$from, $to] = $this->ledger->leaveYearPeriod($this->ledger->leaveYear($day));

        return $employee->leaveRequests
            ->groupBy('leave_type_id')
            ->map(function (Collection $leaves) use ($from, $to): array {
                $type = $leaves->first()->leaveType;
                $isHourly = $type->unit === 'hours';
                $count = $isHourly
                    ? (float) $leaves->sum('hours')
                    : $leaves->sum(fn (LeaveRequest $leave): int => $this->requests->daysWithin($leave, $from, $to));

                return ['type' => $type->name, 'count' => $count, 'length' => LeaveRequest::length((int) $count, $isHourly ? $count : null)];
            })
            ->sortByDesc('count')
            ->map(fn (array $row): array => ['type' => $row['type'], 'length' => $row['length']])
            ->values()
            ->all();
    }

    /** @return list<array{type: string, added: int, deducted: int, remaining: int}> A leave given back counts as never deducted. */
    private function balances(Employee $employee): array
    {
        $sums = $employee->leaveLedger()
            ->toBase()
            ->selectRaw('leave_type_id, kind, sum(amount) as total')
            ->groupBy('leave_type_id', 'kind')
            ->get()
            ->groupBy('leave_type_id');

        return LeaveType::query()
            ->where('has_balance', true)
            ->orderBy('id')
            ->get()
            ->map(function (LeaveType $type) use ($sums): array {
                $rows = $sums->get($type->getKey(), collect());
                $remaining = (int) $rows->sum('total');
                $deducted = -(int) $rows
                    ->whereIn('kind', [LeaveLedgerEntry::KIND_DEDUCTION, LeaveLedgerEntry::KIND_REVERSAL, LeaveLedgerEntry::KIND_EXPIRY])
                    ->sum('total');

                return ['type' => $type->name, 'added' => $remaining + $deducted, 'deducted' => $deducted, 'remaining' => $remaining];
            })
            ->all();
    }
}
