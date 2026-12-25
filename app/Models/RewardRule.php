<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RewardRule extends Model
{
    public const TYPE_LEAVE_DAYS = 'leave_days';

    public const TYPE_VALUE = 'value';

    /** @var list<string> */
    protected $fillable = [
        'name',
        'points_required',
        'reward_type',
        'reward_days',
        'reward_value',
        'leave_type_id',
        'is_active',
        'effective_from',
        'effective_to',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'reward_value' => 'decimal:2',
        ];
    }

    /** A reward paid in days of leave, rather than a value that is only recorded. */
    public function givesLeave(): bool
    {
        return $this->reward_type === self::TYPE_LEAVE_DAYS;
    }

    /** A leave reward saved without its days, so approving it would add nothing to the balance. */
    public function isMissingDays(): bool
    {
        return $this->givesLeave() && (int) $this->reward_days < 1;
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** Rules in force on the given day. */
    public function scopeInForce(Builder $query, CarbonInterface $day): void
    {
        $query->where('is_active', true)
            ->where(fn (Builder $from) => $from->whereNull('effective_from')->orWhereDate('effective_from', '<=', $day->toDateString()))
            ->where(fn (Builder $until) => $until->whereNull('effective_to')->orWhereDate('effective_to', '>=', $day->toDateString()));
    }
}
