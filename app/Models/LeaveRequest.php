<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveRequest extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_TAKEN = 'taken';

    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'leave_type_id',
        'starts_on',
        'ends_on',
        'days',
        'hours',
        'status',
        'notes',
        'submitted_by',
        'decided_by',
        'decided_at',
        'decision_reason',
        'exception_reason',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'decided_at' => 'datetime',
            'days' => 'integer',
            'hours' => 'decimal:2',
        ];
    }

    /** An archived employee keeps their past leave in the reports and the calendar. @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** @return HasMany<LeaveAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(LeaveAttachment::class);
    }

    /** Requests that hold dates: submitted or approved. */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', [self::STATUS_REQUESTED, self::STATUS_APPROVED]);
    }

    /** @param  Builder<LeaveRequest>  $query */
    public function scopeOverlapping(Builder $query, CarbonInterface $from, CarbonInterface $to): void
    {
        $query->whereDate('starts_on', '<=', $to->toDateString())
            ->whereDate('ends_on', '>=', $from->toDateString());
    }
}
