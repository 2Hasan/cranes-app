<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only points ledger. Earn and redeem are signed (redeem is negative). A correction is a reversal entry.
 */
class PointsLedgerEntry extends Model
{
    public const KIND_EARN = 'earn';

    public const KIND_REDEEM = 'redeem';

    public const KIND_ADJUST = 'adjust';

    public const KIND_REVERSE = 'reverse';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'points_task_id',
        'kind',
        'points',
        'source_type',
        'source_id',
        'reference',
        'idempotency_key',
        'operation_date',
        'status',
        'approved_by',
        'approved_at',
        'note',
        'created_by',
        'created_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'points' => 'integer',
            'operation_date' => 'date',
            'approved_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Only the approval decision of a pending entry may change; everything else is a reversal entry.
        static::updating(function (PointsLedgerEntry $entry): bool {
            $decisionFields = ['status', 'approved_by', 'approved_at', 'note'];

            if ($entry->getOriginal('status') === self::STATUS_PENDING && array_diff(array_keys($entry->getDirty()), $decisionFields) === []) {
                return true;
            }

            throw new LogicException('قيد النقاط لا يُعدَّل. التصحيح يتم بقيد عكسي.');
        });

        static::deleting(function (): void {
            throw new LogicException('قيد النقاط لا يُحذف.');
        });
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<PointsTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(PointsTask::class, 'points_task_id');
    }

    /** @param  Builder<PointsLedgerEntry>  $query */
    public function scopeApproved(Builder $query): void
    {
        $query->where('status', self::STATUS_APPROVED);
    }
}
