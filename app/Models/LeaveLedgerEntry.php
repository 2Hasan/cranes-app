<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only leave balance ledger. Corrections are reversal entries, never edits or deletes.
 */
class LeaveLedgerEntry extends Model
{
    public const KIND_ACCRUAL = 'accrual';

    public const KIND_DEDUCTION = 'deduction';

    public const KIND_REVERSAL = 'reversal';

    public const KIND_ADJUSTMENT = 'adjustment';

    public const KIND_REWARD_CREDIT = 'reward_credit';

    /** No longer posted: entries made while the balance carried over had a cap. */
    public const KIND_EXPIRY = 'expiry';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'leave_type_id',
        'entry_date',
        'kind',
        'amount',
        'reason',
        'source_type',
        'source_id',
        'idempotency_key',
        'created_by',
        'created_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'amount' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('قيد الرصيد لا يُعدَّل.'));
        static::deleting(fn () => throw new \LogicException('قيد الرصيد لا يُحذف.'));
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }
}
