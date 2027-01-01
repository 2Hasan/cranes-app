<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Leave balances as a ledger. The remaining balance is always the sum of the entries.
 * Every entry has an idempotency key, so running an accrual twice never credits twice.
 */
class LeaveLedger
{
    public function __construct(
        private WorkforceSettings $settings,
        private AuditLogger $audit,
    ) {}

    public function balance(Employee $employee, LeaveType $type): int
    {
        return (int) LeaveLedgerEntry::query()
            ->where('employee_id', $employee->getKey())
            ->where('leave_type_id', $type->getKey())
            ->sum('amount');
    }

    /** The leave year a day falls in, named by the year it starts in. */
    public function leaveYear(CarbonImmutable $day): int
    {
        return $day->format('m-d') >= (string) $this->settings->get('leave_year_start') ? $day->year : $day->year - 1;
    }

    /** @return array{CarbonImmutable, CarbonImmutable} The first and the last day of a leave year. */
    public function leaveYearPeriod(int $year): array
    {
        $first = CarbonImmutable::parse("{$year}-".$this->settings->get('leave_year_start'));

        return [$first, $first->addYear()->subDay()];
    }

    /**
     * Credits the year's annual entitlement once per employee, type and year. What is left of the balance carries
     * into the new year, all of it unless the settings cap it: then what is above the cap expires first.
     */
    public function accrueAnnual(Employee $employee, LeaveType $type, int $year, ?User $by = null): ?LeaveLedgerEntry
    {
        $accrualKey = "accrual:{$employee->getKey()}:{$type->getKey()}:{$year}";

        if (LeaveLedgerEntry::query()->where('idempotency_key', $accrualKey)->exists()) {
            return null;
        }

        return DB::transaction(function () use ($employee, $type, $year, $by, $accrualKey): LeaveLedgerEntry {
            $cap = (int) $this->settings->get('leave_carry_over_max_days');
            $excess = $this->balance($employee, $type) - $cap;

            if ($cap > 0 && $excess > 0) {
                $this->post(
                    employee: $employee,
                    type: $type,
                    kind: LeaveLedgerEntry::KIND_EXPIRY,
                    amount: -$excess,
                    key: "expiry:{$employee->getKey()}:{$type->getKey()}:{$year}",
                    reason: 'انتهاء الرصيد فوق سقف الترحيل ('.ArabicCount::days($cap).')',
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

    /** Adds days to a balance by hand. Days below zero are taken off it, which is how a mistake is corrected. */
    public function adjust(Employee $employee, LeaveType $type, int $days, string $reason, User $by): LeaveLedgerEntry
    {
        if (! $type->has_balance) {
            throw ValidationException::withMessages(['leave_type_id' => $type->label().' ليس لها رصيد.']);
        }

        return DB::transaction(function () use ($employee, $type, $days, $reason, $by): LeaveLedgerEntry {
            $this->audit->record(action: 'leave.adjust', subject: $employee, after: ['type' => $type->code, 'days' => $days], reason: $reason);

            return $this->post(
                employee: $employee,
                type: $type,
                kind: LeaveLedgerEntry::KIND_ADJUSTMENT,
                amount: $days,
                key: 'adjust:'.Str::uuid(),
                reason: $reason,
                by: $by,
            );
        });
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
