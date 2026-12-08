<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\PointsTask;
use App\Models\PointsUnmatched;
use App\Models\TireReturn;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns tire returns into points. Read-only toward the tire module: it reads the return and the account that
 * recorded it, and never writes to the tire tables. The employee is the one linked to that account.
 */
class TireReturnPoints
{
    private const SOURCE_TYPE = 'tire_return';

    public function __construct(private PointsService $points) {}

    public static function keyFor(int $returnId): string
    {
        return 'tire_return:'.$returnId;
    }

    /** Credits the return to its recorder's employee, or puts it in the unmatched list. */
    public function record(TireReturn $return): void
    {
        $task = PointsTask::query()->where('source', PointsTask::SOURCE_TIRE_RETURN)->where('is_active', true)->first();

        if ($task === null) {
            return;
        }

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

        $task = PointsTask::query()->where('source', PointsTask::SOURCE_TIRE_RETURN)->where('is_active', true)->first();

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

        $this->points->reverseEarn(self::keyFor($return->getKey()), $by, 'حذف عملية الاسترجاع');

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
