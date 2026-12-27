<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Models\PointsUnmatched;
use App\Models\TireReturn;
use App\Models\TireTransfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns tire transfers and returns into points for each employee who took the tires or brought them back. One recorded
 * when the name was typed has no employees on it: a return goes to the one linked to the account that recorded it, and
 * a transfer earns nothing until employees are chosen.
 */
class TirePoints
{
    public function __construct(private PointsService $points) {}

    /** Credits a movement to those it has earned nothing for yet, so running it again changes nothing. */
    public function record(TireTransfer|TireReturn $movement): void
    {
        $task = $this->task($this->source($movement));

        if ($task === null) {
            return;
        }

        $employees = $movement->employees()->get();

        if ($employees->isEmpty()) {
            if ($movement instanceof TireReturn) {
                $this->recordForRecorder($movement, $task);
            }

            return;
        }

        $earned = $this->earnings($movement)->pluck('employee_id');

        foreach ($employees->whereNotIn('id', $earned) as $employee) {
            $this->earn($movement, $employee, $task);
        }
    }

    /**
     * Moves the points after an edit changed who took the tires or brought them back: those no longer on it give theirs
     * back, and those added get them. Whoever stays keeps what they have, points a supervisor refused included.
     *
     * @param  list<int>  $added
     */
    public function follow(TireTransfer|TireReturn $movement, array $added): void
    {
        $by = auth()->user() ?? $this->systemUser();
        $employees = $movement->employees()->get();

        $this->takeBack($movement, $by, $movement instanceof TireReturn ? 'تغيّر من رجّع المطاط' : 'تغيّر من أخذ المطاط', $employees->modelKeys());

        PointsUnmatched::query()
            ->where('source_type', $this->source($movement))
            ->where('source_id', $movement->getKey())
            ->where('status', PointsUnmatched::STATUS_OPEN)
            ->update([
                'status' => PointsUnmatched::STATUS_RESOLVED,
                'resolved_employee_id' => $employees->count() === 1 ? $employees->first()->getKey() : null,
                'resolved_by' => $by->getKey(),
                'resolved_at' => now(),
            ]);

        $task = $this->task($this->source($movement));
        $standing = $this->standing($movement)->pluck('employee_id');

        foreach ($task === null ? [] : $employees->whereIn('id', $added)->whereNotIn('id', $standing) as $employee) {
            $this->earn($movement, $employee, $task);
        }
    }

    /** Which task the movement counts for. Its points entries carry the same name. */
    private function source(TireTransfer|TireReturn $movement): string
    {
        return $movement instanceof TireReturn ? PointsTask::SOURCE_TIRE_RETURN : PointsTask::SOURCE_TIRE_TRANSFER;
    }

    private function keyFor(string $source, int $id): string
    {
        return $source.':'.$id;
    }

    private function task(string $source): ?PointsTask
    {
        return PointsTask::query()->where('source', $source)->where('is_active', true)->first();
    }

    /** @return Builder<PointsLedgerEntry> Everything the movement ever earned, for anyone. */
    private function earnings(TireTransfer|TireReturn $movement): Builder
    {
        return PointsLedgerEntry::query()
            ->where('source_type', $this->source($movement))
            ->where('source_id', $movement->getKey())
            ->where('kind', PointsLedgerEntry::KIND_EARN);
    }

    /** @return Collection<int, PointsLedgerEntry> What the movement earned and was neither refused nor taken back. */
    private function standing(TireTransfer|TireReturn $movement): Collection
    {
        $earnings = $this->earnings($movement)->where('status', '!=', PointsLedgerEntry::STATUS_REJECTED)->get();
        $reversed = PointsLedgerEntry::query()
            ->whereIn('idempotency_key', $earnings->map(fn (PointsLedgerEntry $earning): string => 'reverse:'.$earning->idempotency_key))
            ->pluck('idempotency_key');

        return $earnings->reject(fn (PointsLedgerEntry $earning): bool => $reversed->contains('reverse:'.$earning->idempotency_key));
    }

    /** @param  list<int>  $except  The employees who keep theirs. */
    private function takeBack(TireTransfer|TireReturn $movement, User $by, string $reason, array $except = []): void
    {
        foreach ($this->standing($movement)->whereNotIn('employee_id', $except) as $earning) {
            $this->points->reverseEarn($earning->idempotency_key, $by, $reason);
        }
    }

    /**
     * A task worth zero earns nothing. The movement stays out of the ledger until the manager sets a value, and the
     * daily sync then credits it. Someone put back on it after leaving it earns under a key of its own, because the
     * first one was taken back.
     */
    private function earn(TireTransfer|TireReturn $movement, Employee $employee, PointsTask $task): void
    {
        if ((int) $task->points === 0) {
            return;
        }

        $source = $this->source($movement);
        $before = $this->earnings($movement)->where('employee_id', $employee->getKey())->count();

        $this->points->earn(
            employee: $employee,
            task: $task,
            operationDate: CarbonImmutable::parse($movement instanceof TireReturn ? $movement->returned_at : $movement->moved_at),
            key: $this->keyFor($source, $movement->getKey()).':'.$employee->getKey().($before === 0 ? '' : ':'.$before),
            sourceType: $source,
            sourceId: $movement->getKey(),
            reference: ($movement instanceof TireReturn ? 'استرجاع مطاط #' : 'نقل مطاط #').$movement->getKey(),
            by: User::query()->find($movement->created_by),
        );
    }

    /** Credits a return without employees to its recorder's employee, or puts it in the unmatched list. */
    private function recordForRecorder(TireReturn $return, PointsTask $task): void
    {
        $day = CarbonImmutable::parse($return->returned_at);
        $recorder = $return->created_by !== null ? User::query()->find($return->created_by) : null;
        $employee = $recorder !== null
            ? Employee::query()->where('user_id', $recorder->getKey())->first()
            : null;

        if ($employee === null) {
            PointsUnmatched::query()->firstOrCreate(
                ['source_type' => PointsTask::SOURCE_TIRE_RETURN, 'source_id' => $return->getKey()],
                [
                    'recorded_by' => $return->created_by,
                    'operation_date' => $day->toDateString(),
                    'reference' => 'استرجاع مطاط #'.$return->getKey(),
                    'status' => PointsUnmatched::STATUS_OPEN,
                ],
            );

            return;
        }

        // A task worth zero earns nothing. The return stays out of the ledger until the manager sets a value,
        // and the daily sync then credits it.
        if ((int) $task->points === 0) {
            return;
        }

        $this->points->earn(
            employee: $employee,
            task: $task,
            operationDate: $day,
            key: $this->keyFor(PointsTask::SOURCE_TIRE_RETURN, $return->getKey()),
            sourceType: PointsTask::SOURCE_TIRE_RETURN,
            sourceId: $return->getKey(),
            reference: 'استرجاع مطاط #'.$return->getKey(),
            by: $recorder,
        );
    }

    /**
     * A supervisor assigns an unmatched return to an employee. It uses the same key as the automatic path,
     * so the return can never earn twice.
     */
    public function assign(PointsUnmatched $unmatched, Employee $employee, User $by): void
    {
        if ($unmatched->status !== PointsUnmatched::STATUS_OPEN) {
            throw ValidationException::withMessages(['status' => 'هذا السجل ليس مفتوحاً.']);
        }

        $task = $this->task(PointsTask::SOURCE_TIRE_RETURN);

        if ($task === null || (int) $task->points === 0) {
            throw ValidationException::withMessages(['points' => 'حدد قيمة نقاط مهمة استرجاع المطاط أولاً.']);
        }

        DB::transaction(function () use ($unmatched, $employee, $by, $task): void {
            $this->points->earn(
                employee: $employee,
                task: $task,
                operationDate: CarbonImmutable::parse($unmatched->operation_date),
                key: $this->keyFor(PointsTask::SOURCE_TIRE_RETURN, $unmatched->source_id),
                sourceType: PointsTask::SOURCE_TIRE_RETURN,
                sourceId: $unmatched->source_id,
                reference: $unmatched->reference,
                by: $by,
            );

            $unmatched->update([
                'status' => PointsUnmatched::STATUS_RESOLVED,
                'resolved_employee_id' => $employee->getKey(),
                'resolved_by' => $by->getKey(),
                'resolved_at' => now(),
            ]);
        });
    }

    /** A supervisor rejects an unmatched return. It earns nothing, and the reason is kept in the audit log. */
    public function reject(PointsUnmatched $unmatched, User $by, string $reason): void
    {
        if ($unmatched->status !== PointsUnmatched::STATUS_OPEN) {
            throw ValidationException::withMessages(['status' => 'هذا السجل ليس مفتوحاً.']);
        }

        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الرفض.']);
        }

        $unmatched->update([
            'status' => PointsUnmatched::STATUS_REJECTED,
            'resolved_by' => $by->getKey(),
            'resolved_at' => now(),
        ]);
    }

    /** A deleted movement takes its points back. The user who deleted it is recorded as the reverser. */
    public function forget(TireTransfer|TireReturn $movement, ?User $by = null): void
    {
        $by ??= auth()->user() ?? $this->systemUser();

        $this->takeBack($movement, $by, $movement instanceof TireReturn ? 'حذف عملية الاسترجاع' : 'حذف عملية النقل');

        PointsUnmatched::query()
            ->where('source_type', $this->source($movement))
            ->where('source_id', $movement->getKey())
            ->where('status', PointsUnmatched::STATUS_OPEN)
            ->update(['status' => PointsUnmatched::STATUS_REJECTED]);
    }

    /**
     * Safety net: records every return again, and every transfer with employees on it. Keys make the rerun harmless.
     * Returns how many were processed.
     */
    public function syncAll(): int
    {
        $count = 0;

        foreach ([TireReturn::query(), TireTransfer::query()->whereHas('employees')] as $movements) {
            $movements->orderBy('id')->chunkById(200, function (Collection $chunk) use (&$count): void {
                foreach ($chunk as $movement) {
                    $this->record($movement);
                    $count++;
                }
            });
        }

        return $count;
    }

    private function systemUser(): User
    {
        return User::query()->orderBy('id')->firstOrFail();
    }
}
