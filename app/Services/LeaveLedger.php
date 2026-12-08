<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Leave balances as a ledger. The remaining balance is always the sum of the entries.
 * Every entry has an idempotency key, so running an accrual twice never credits twice.
 */
class LeaveLedger
{
    public function __construct(private WorkforceSettings $settings) {}

    public function balance(Employee $employee, LeaveType $type): int
    {
        return (int) LeaveLedgerEntry::query()
            ->where('employee_id', $employee->getKey())
            ->where('leave_type_id', $type->getKey())
            ->sum('amount');
    }

    /**
     * Credits the year's annual entitlement once per employee, type and year.
     */
    public function accrueAnnual(Employee $employee, LeaveType $type, int $year, ?User $by = null): ?LeaveLedgerEntry
    {
        $days = (int) $this->settings->get('annual_leave_days');

        return $this->post(
            employee: $employee,
            type: $type,
            kind: LeaveLedgerEntry::KIND_ACCRUAL,
            amount: $days,
            key: "accrual:{$employee->getKey()}:{$type->getKey()}:{$year}",
            reason: "استحقاق سنة {$year}",
            by: $by,
        );
    }

    /**
     * Posts an entry unless one with the same key already exists. Returns null when it already exists.
     */
    public function post(
        Employee $employee,
        LeaveType $type,
        string $kind,
        int $amount,
        string $key,
        ?string $reason = null,
        ?User $by = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
    ): ?LeaveLedgerEntry {
        if (LeaveLedgerEntry::query()->where('idempotency_key', $key)->exists()) {
            return null;
        }

        return DB::transaction(function () use ($employee, $type, $kind, $amount, $key, $reason, $by, $sourceType, $sourceId): LeaveLedgerEntry {
            return LeaveLedgerEntry::query()->create([
                'employee_id' => $employee->getKey(),
                'leave_type_id' => $type->getKey(),
                'entry_date' => CarbonImmutable::today()->toDateString(),
                'kind' => $kind,
                'amount' => $amount,
                'reason' => $reason,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'idempotency_key' => $key,
                'created_by' => $by?->getKey(),
                'created_at' => now(),
            ]);
        });
    }
}
