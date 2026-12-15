<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class RosterEntry extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_OFF = 'off';

    public const STATUS_LEAVE = 'leave';

    public const STATUS_ABSENT = 'absent';

    public const STATUS_COVER = 'cover';

    public const SOURCE_PATTERN = 'pattern';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_COVER = 'cover';

    /** @var list<string> */
    protected $fillable = [
        'roster_version_id',
        'employee_id',
        'work_date',
        'shift_type_id',
        'call_sign_id',
        'off_label',
        'status',
        'source',
        'starts_at',
        'ends_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<RosterVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(RosterVersion::class, 'roster_version_id');
    }

    /** An archived employee stays on the schedules that already named them. @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<ShiftType, $this> */
    public function shiftType(): BelongsTo
    {
        return $this->belongsTo(ShiftType::class);
    }

    /** @return BelongsTo<CallSign, $this> */
    public function callSign(): BelongsTo
    {
        return $this->belongsTo(CallSign::class);
    }

    /** @return HasOne<CallSignUsage, $this> */
    public function usage(): HasOne
    {
        return $this->hasOne(CallSignUsage::class, 'roster_entry_id');
    }

    public function isWorking(): bool
    {
        return $this->shift_type_id !== null
            && in_array($this->status, [self::STATUS_SCHEDULED, self::STATUS_COVER], true);
    }

    /** @param  Builder<RosterEntry>  $query */
    public function scopeWorking(Builder $query): void
    {
        $query->whereNotNull('shift_type_id')
            ->whereIn('status', [self::STATUS_SCHEDULED, self::STATUS_COVER]);
    }

    /**
     * The shift the employee is in at the given moment, across midnight, or null.
     */
    public static function currentFor(int $employeeId, CarbonInterface $now, int $versionId): ?self
    {
        return self::query()
            ->where('roster_version_id', $versionId)
            ->where('employee_id', $employeeId)
            ->working()
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now)
            ->first();
    }
}
