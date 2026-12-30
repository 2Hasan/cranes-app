<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Points as an append-only ledger. Each entry has an idempotency key, so an event processed twice counts once.
 * Earnings are pending until approved, unless the task approves automatically.
 */
class PointsService
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * Records an earning. Returns null when an entry with the same key already exists.
     */
    public function earn(
        Employee $employee,
        PointsTask $task,
        CarbonImmutable $operationDate,
        string $key,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $reference = null,
        ?User $by = null,
        ?string $note = null,
    ): ?PointsLedgerEntry {
        if (PointsLedgerEntry::query()->where('idempotency_key', $key)->exists()) {
            return null;
        }

        $auto = (bool) $task->approves_automatically;

        $entry = DB::transaction(function () use ($employee, $task, $operationDate, $key, $sourceType, $sourceId, $reference, $by, $note, $auto): PointsLedgerEntry {
            return PointsLedgerEntry::query()->create([
                'employee_id' => $employee->getKey(),
                'points_task_id' => $task->getKey(),
                'kind' => PointsLedgerEntry::KIND_EARN,
                'points' => (int) $task->points,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reference' => $reference,
                'idempotency_key' => $key,
                'operation_date' => $operationDate->toDateString(),
                'status' => $auto ? PointsLedgerEntry::STATUS_APPROVED : PointsLedgerEntry::STATUS_PENDING,
                'approved_by' => $auto ? $by?->getKey() : null,
                'approved_at' => $auto ? now() : null,
                'note' => $note,
                'created_by' => $by?->getKey(),
                'created_at' => now(),
            ]);
        });

        if ($auto) {
            $this->refreshRewards($employee);
        }

        return $entry;
    }

    /**
     * Opens the reward claims the employee's balance now reaches. Rewards are checked whenever points become approved.
     * Someone deleted is due none.
     */
    private function refreshRewards(Employee $employee): void
    {
        if ($employee->trashed()) {
            return;
        }

        app(RewardService::class)->refreshEligibility($employee, CarbonImmutable::today());
    }

    /**
     * Manual entries for one or several employees. Each one starts pending and needs approval.
     *
     * @param  list<Employee>  $employees
     * @return Collection<int, PointsLedgerEntry>
     */
    public function manual(array $employees, PointsTask $task, CarbonImmutable $operationDate, ?string $note, User $by): Collection
    {
        return DB::transaction(function () use ($employees, $task, $operationDate, $note, $by): Collection {
            return collect($employees)->map(fn (Employee $employee): PointsLedgerEntry => $this->earn(
                employee: $employee,
                task: $task,
                operationDate: $operationDate,
                key: 'manual:'.Str::uuid(),
                sourceType: PointsTask::class,
                sourceId: $task->getKey(),
                by: $by,
                note: $note,
            ));
        });
    }

    /** A supervisor approves a pending earning. */
    public function approve(PointsLedgerEntry $entry, User $by): PointsLedgerEntry
    {
        if ($entry->status !== PointsLedgerEntry::STATUS_PENDING || $entry->kind !== PointsLedgerEntry::KIND_EARN) {
            throw ValidationException::withMessages(['status' => 'هذه الإضافة ليست بانتظار الاعتماد.']);
        }

        $entry->update([
            'status' => PointsLedgerEntry::STATUS_APPROVED,
            'approved_by' => $by->getKey(),
            'approved_at' => now(),
        ]);

        $this->audit->record(action: 'points.approve', subject: $entry);

        $this->refreshRewards($entry->employee);

        return $entry;
    }

    public function reject(PointsLedgerEntry $entry, User $by, string $reason): PointsLedgerEntry
    {
        if ($entry->status !== PointsLedgerEntry::STATUS_PENDING || blank($reason)) {
            throw ValidationException::withMessages(['status' => 'لا يمكن رفض هذه الإضافة بدون سبب، أو ليست بانتظار الاعتماد.']);
        }

        $entry->update([
            'status' => PointsLedgerEntry::STATUS_REJECTED,
            'approved_by' => $by->getKey(),
            'approved_at' => now(),
            'note' => $reason,
        ]);

        $this->audit->record(action: 'points.reject', subject: $entry, reason: $reason);

        return $entry;
    }

    /**
     * Reverses an earning by its key. Nothing happens when the earning is missing or already reversed.
     */
    public function reverseEarn(string $key, User $by, string $reason): ?PointsLedgerEntry
    {
        $earn = PointsLedgerEntry::query()->where('idempotency_key', $key)->where('kind', PointsLedgerEntry::KIND_EARN)->first();

        if ($earn === null || PointsLedgerEntry::query()->where('idempotency_key', 'reverse:'.$key)->exists()) {
            return null;
        }

        // A pending earning was never counted, so it is rejected rather than reversed.
        if ($earn->status === PointsLedgerEntry::STATUS_PENDING) {
            $earn->update(['status' => PointsLedgerEntry::STATUS_REJECTED, 'note' => $reason]);

            return null;
        }

        $reversal = DB::transaction(function () use ($earn, $key, $by, $reason): PointsLedgerEntry {
            $reversal = PointsLedgerEntry::query()->create([
                'employee_id' => $earn->employee_id,
                'points_task_id' => $earn->points_task_id,
                'kind' => PointsLedgerEntry::KIND_REVERSE,
                'points' => -(int) $earn->points,
                'source_type' => $earn->source_type,
                'source_id' => $earn->source_id,
                'reference' => $earn->reference,
                'idempotency_key' => 'reverse:'.$key,
                'operation_date' => now()->toDateString(),
                'status' => PointsLedgerEntry::STATUS_APPROVED,
                'approved_by' => $by->getKey(),
                'approved_at' => now(),
                'note' => $reason,
                'created_by' => $by->getKey(),
                'created_at' => now(),
            ]);

            $this->audit->record(action: 'points.reverse', subject: $earn, reason: $reason);

            return $reversal;
        });

        app(RewardService::class)->withdrawUncovered($earn->employee, $by);

        return $reversal;
    }

    /**
     * Takes points for a claimed reward. The key makes a second payout of the same claim impossible.
     */
    public function redeem(Employee $employee, int $points, string $key, User $by, string $reason): ?PointsLedgerEntry
    {
        if (PointsLedgerEntry::query()->where('idempotency_key', $key)->exists()) {
            return null;
        }

        return DB::transaction(function () use ($employee, $points, $key, $by, $reason): ?PointsLedgerEntry {
            // The row lock makes two claims of the same employee run one after the other, so the balance check holds.
            Employee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();

            if ($this->balance($employee) < $points) {
                throw ValidationException::withMessages(['points' => 'الرصيد لا يكفي لهذه المكافأة.']);
            }

            return PointsLedgerEntry::query()->create([
                'employee_id' => $employee->getKey(),
                'kind' => PointsLedgerEntry::KIND_REDEEM,
                'points' => -$points,
                'idempotency_key' => $key,
                'operation_date' => now()->toDateString(),
                'status' => PointsLedgerEntry::STATUS_APPROVED,
                'approved_by' => $by->getKey(),
                'approved_at' => now(),
                'note' => $reason,
                'created_by' => $by->getKey(),
                'created_at' => now(),
            ]);
        });
    }

    /**
     * Corrects a manual addition. The old entry is rejected while pending, or reversed once approved, and a new
     * pending entry replaces it with the new task, date and note, so the ledger keeps its history.
     */
    public function correctManual(PointsLedgerEntry $entry, PointsTask $task, CarbonImmutable $operationDate, ?string $note, User $by): PointsLedgerEntry
    {
        if ($entry->kind !== PointsLedgerEntry::KIND_EARN || ! str_starts_with((string) $entry->idempotency_key, 'manual:')) {
            throw ValidationException::withMessages(['entry' => 'يمكن تعديل الإضافات اليدوية فقط.']);
        }

        if ($entry->status === PointsLedgerEntry::STATUS_PENDING) {
            $this->reject($entry, $by, 'استُبدلت بتعديل على الإضافة');
        } else {
            $this->reverseEarn($entry->idempotency_key, $by, 'استُبدلت بتعديل على الإضافة');
        }

        return $this->manual([$entry->employee], $task, $operationDate, $note, $by)->first();
    }

    /** Available points: approved entries of every kind, signed. */
    public function balance(Employee $employee): int
    {
        return (int) PointsLedgerEntry::query()
            ->where('employee_id', $employee->getKey())
            ->approved()
            ->sum('points');
    }

    /** Approved points earned (earn entries only). */
    public function earned(Employee $employee): int
    {
        return (int) PointsLedgerEntry::query()
            ->where('employee_id', $employee->getKey())
            ->where('kind', PointsLedgerEntry::KIND_EARN)
            ->approved()
            ->sum('points');
    }

    /** Approved points used for rewards (as a positive number). */
    public function redeemed(Employee $employee): int
    {
        return (int) abs(PointsLedgerEntry::query()
            ->where('employee_id', $employee->getKey())
            ->where('kind', PointsLedgerEntry::KIND_REDEEM)
            ->approved()
            ->sum('points'));
    }
}
