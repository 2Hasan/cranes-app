<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Models\PointsUnmatched;
use App\Models\TireReturn;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns tire returns into points for each employee who brought the tires back. A return recorded when the name was typed
 * has no employees on it, so it goes to the one linked to the account that recorded it.
 */
class TireReturnPoints
{
    private const SOURCE_TYPE = 'tire_return';

    public function __construct(private PointsService $points) {}

    public static function keyFor(int $returnId): string
    {
        return 'tire_return:'.$returnId;
    }

    /** Credits a return to those it has earned nothing for yet, so running it again changes nothing. */
    public function record(TireReturn $return): void
    {
        $task = $this->task();

        if ($task === null) {
            return;
        }

        $employees = $return->employees()->get();

        if ($employees->isEmpty()) {
            $this->recordForRecorder($return, $task);

            return;
        }

        $earned = $this->earnings($return)->pluck('employee_id');

        foreach ($employees->whereNotIn('id', $earned) as $employee) {
            $this->earn($return, $employee, $task);
        }
    }

    /**
     * Moves the points after an edit changed who brought the tires back: those no longer on the return give theirs back,
     * and those added get them. Whoever stays keeps what they have, points a supervisor refused included.
     *
     * @param  list<int>  $added
     */
    public function follow(TireReturn $return, array $added): void
    {
        $by = auth()->user() ?? $this->systemUser();
        $employees = $return->employees()->get();

        $this->takeBack($return, $by, 'تغيّر من رجّع المطاط', $employees->modelKeys());

        PointsUnmatched::query()
            ->where('source_type', self::SOURCE_TYPE)
            ->where('source_id', $return->getKey())
            ->where('status', PointsUnmatched::STATUS_OPEN)
            ->update([
                'status' => PointsUnmatched::STATUS_RESOLVED,
                'resolved_employee_id' => $employees->count() === 1 ? $employees->first()->getKey() : null,
                'resolved_by' => $by->getKey(),
                'resolved_at' => now(),
            ]);

        $task = $this->task();
        $standing = $this->standing($return)->pluck('employee_id');

        foreach ($task === null ? [] : $employees->whereIn('id', $added)->whereNotIn('id', $standing) as $employee) {
            $this->earn($return, $employee, $task);
        }
    }

    private function task(): ?PointsTask
    {
        return PointsTask::query()->where('source', PointsTask::SOURCE_TIRE_RETURN)->where('is_active', true)->first();
    }

    /** @return Builder<PointsLedgerEntry> Everything the return ever earned, for anyone. */
    private function earnings(TireReturn $return): Builder
    {
        return PointsLedgerEntry::query()
            ->where('source_type', self::SOURCE_TYPE)
            ->where('source_id', $return->getKey())
            ->where('kind', PointsLedgerEntry::KIND_EARN);
    }

    /** @return Collection<int, PointsLedgerEntry> What the return earned and was neither refused nor taken back. */
    private function standing(TireReturn $return): Collection
    {
        $earnings = $this->earnings($return)->where('status', '!=', PointsLedgerEntry::STATUS_REJECTED)->get();
        $reversed = PointsLedgerEntry::query()
            ->whereIn('idempotency_key', $earnings->map(fn (PointsLedgerEntry $earning): string => 'reverse:'.$earning->idempotency_key))
            ->pluck('idempotency_key');

        return $earnings->reject(fn (PointsLedgerEntry $earning): bool => $reversed->contains('reverse:'.$earning->idempotency_key));
    }

    /** @param  list<int>  $except  The employees who keep theirs. */
    private function takeBack(TireReturn $return, User $by, string $reason, array $except = []): void
    {
        foreach ($this->standing($return)->whereNotIn('employee_id', $except) as $earning) {
            $this->points->reverseEarn($earning->idempotency_key, $by, $reason);
        }
    }

    /**
     * A task worth zero earns nothing. The return stays out of the ledger until the manager sets a value, and the daily
     * sync then credits it. Someone put back on a return after leaving it earns under a key of its own, because the
     * first one was taken back.
     */
    private function earn(TireReturn $return, Employee $employee, PointsTask $task): void
    {
        if ((int) $task->points === 0) {
            return;
        }

        $before = $this->earnings($return)->where('employee_id', $employee->getKey())->count();

        $this->points->earn(
            employee: $employee,
            task: $task,
            operationDate: CarbonImmutable::parse($return->returned_at),
            key: self::keyFor($return->getKey()).':'.$employee->getKey().($before === 0 ? '' : ':'.$before),
            sourceType: self::SOURCE_TYPE,
            sourceId: $return->getKey(),
            reference: 'استرجاع مطاط #'.$return->getKey(),
            by: User::query()->find($return->created_by),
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
                ['source_type' => self::SOURCE_TYPE, 'source_id' => $return->getKey()],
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
            key: self::keyFor($return->getKey()),
            sourceType: self::SOURCE_TYPE,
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

        $task = $this->task();

        if ($task === null || (int) $task->points === 0) {
            throw ValidationException::withMessages(['points' => 'حدد قيمة نقاط مهمة استرجاع المطاط أولاً.']);
        }

        DB::transaction(function () use ($unmatched, $employee, $by, $task): void {
            $this->points->earn(
                employee: $employee,
                task: $task,
                operationDate: CarbonImmutable::parse($unmatched->operation_date),
                key: self::keyFor($unmatched->source_id),
                sourceType: self::SOURCE_TYPE,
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

    /** A deleted return takes its points back. The user who deleted it is recorded as the reverser. */
    public function forget(TireReturn $return, ?User $by = null): void
    {
        $by ??= auth()->user() ?? $this->systemUser();

        $this->takeBack($return, $by, 'حذف عملية الاسترجاع');

        PointsUnmatched::query()
            ->where('source_type', self::SOURCE_TYPE)
            ->where('source_id', $return->getKey())
            ->where('status', PointsUnmatched::STATUS_OPEN)
            ->update(['status' => PointsUnmatched::STATUS_REJECTED]);
    }

    /**
     * Safety net: records every return again. Keys make the rerun harmless. Returns how many were processed.
     */
    public function syncAll(): int
    {
        $count = 0;

        TireReturn::query()->orderBy('id')->chunkById(200, function ($returns) use (&$count): void {
            foreach ($returns as $return) {
                $this->record($return);
                $count++;
            }
        });

        return $count;
    }

    private function systemUser(): User
    {
        return User::query()->orderBy('id')->firstOrFail();
    }
}
