<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class PointClaim extends Model
{
    public const STATUS_ELIGIBLE = 'eligible';

    public const STATUS_REQUESTED = 'requested';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'reward_rule_id',
        'status',
        'points_snapshot',
        'requested_at',
        'decided_by',
        'decided_at',
        'decision_note',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_ELIGIBLE => 'مستحقة',
            self::STATUS_REQUESTED => 'مطلوبة',
            self::STATUS_APPROVED => 'معتمدة ومصروفة',
            self::STATUS_REJECTED => 'مرفوضة',
            default => $status,
        };
    }

    /** The colour of a status, as Filament names it. */
    public static function statusColor(string $status): string
    {
        return match ($status) {
            self::STATUS_ELIGIBLE, self::STATUS_REQUESTED => 'warning',
            self::STATUS_APPROVED => 'success',
            self::STATUS_REJECTED => 'danger',
            default => 'gray',
        };
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<RewardRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(RewardRule::class, 'reward_rule_id');
    }

    /** The days this reward added to a leave balance. @return MorphOne<LeaveLedgerEntry, $this> */
    public function leaveCredit(): MorphOne
    {
        return $this->morphOne(LeaveLedgerEntry::class, 'source')->where('kind', LeaveLedgerEntry::KIND_REWARD_CREDIT);
    }

    /** Approved for days of leave that never reached the balance, because the rule had no days then. */
    public function isMissingLeaveCredit(): bool
    {
        return $this->status === self::STATUS_APPROVED && $this->rule->givesLeave() && $this->leaveCredit === null;
    }
}
