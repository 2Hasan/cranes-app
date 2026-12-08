<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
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
     * Credits the year's annual entitlement once per employee, type and year. Before crediting, the balance
     * above the carry-over cap expires, so only the cap carries into the new year.
     */
    public function accrueAnnual(Employee $employee, LeaveType $type, int $year, ?User $by = null): ?LeaveLedgerEntry
    {
        $accrualKey = "accrual:{$employee->getKey()}:{$type->getKey()}:{$year}";

        if (LeaveLedgerEntry::query()->where('idempotency_key', $accrualKey)->exists()) {
            return null;
        }

        return DB::transaction(function () use ($employee, $type, $year, $by, $accrualKey): LeaveLedgerEntry {
            $cap = (int) $this->settings->get('leave_carry_over_cap_days');
            $excess = $this->balance($employee, $type) - $cap;

            if ($excess > 0) {
                $this->post(
                    employee: $employee,
                    type: $type,
                    kind: LeaveLedgerEntry::KIND_EXPIRY,
                    amount: -$excess,
                    key: "expiry:{$employee->getKey()}:{$type->getKey()}:{$year}",
                    reason: "انتهاء الرصيد فوق سقف الترحيل ({$cap} يوم)",
                    by: $by,
                );
            }

            return $this->post(
                employee: $employee,
                type: $type,
                kind: LeaveLedgerEntry::KIND_ACCRUAL,
                amount: (int) $this->settings->get('annual_leave_days'),
                key: $accrualKey,
                reason: "استحقاق سنة {$year}",
                by: $by,
            );
        });
    }

    /**
     * Credits the annual entitlement of the year to every active employee. Returns how many were credited.
     * Safe to run again: an employee already credited for the year is skipped.
     */
    public function accrueYearForAll(int $year, ?User $by = null): int
    {
        $type = LeaveType::query()->where('code', 'annual')->where('is_active', true)->first();

        if ($type === null) {
            return 0;
        }

        $credited = 0;

        Employee::query()
            ->where('status', EmployeeStatus::Active)
            ->orderBy('id')
            ->chunkById(200, function ($employees) use ($type, $year, $by, &$credited): void {
                foreach ($employees as $employee) {
                    if ($this->accrueAnnual($employee, $type, $year, $by) !== null) {
                        $credited++;
                    }
                }
            });

        return $credited;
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
