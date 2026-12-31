<?php

namespace App\Models;

use App\Services\Schedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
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

    /** The statuses of a day that has a shift, worked or on leave from it. */
    private const HOLDS_SHIFT = [self::STATUS_SCHEDULED, self::STATUS_COVER, self::STATUS_LEAVE];

    /** The first day off after the shifts. */
    public const REST = 'راحة';

    /** The days off that follow it. They are the cycle's own, not a leave anyone took. */
    public const CYCLE_DAY_OFF = 'إجازة شفت';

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
        'own_day_off',
        'earns_day_off',
        'status',
        'source',
        'starts_at',
        'ends_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['earns_day_off' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'earns_day_off' => 'boolean',
            'work_date' => 'date',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * Stored as a date without a time on every database, so one person has one entry a day on each version.
     *
     * @return Attribute<never, mixed>
     */
    protected function workDate(): Attribute
    {
        return Attribute::set(fn (mixed $value): ?string => $value === null ? null : CarbonImmutable::parse($value)->toDateString());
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

    /**
     * The name of the person's own day off on this date, whether they have it or were given a shift on it. Null when the
     * day was a working day for them, also when they were let off it by hand.
     */
    public function ownDayOff(): ?string
    {
        return $this->status === self::STATUS_OFF && $this->source === self::SOURCE_PATTERN
            ? $this->off_label ?? self::REST
            : $this->own_day_off;
    }

    /** Given a shift on their own day off. A leave taken on that day afterwards does not give the day off back. */
    public function isOnOwnDayOff(): bool
    {
        return $this->own_day_off !== null && $this->shift_type_id !== null && in_array($this->status, self::HOLDS_SHIFT, true);
    }

    /** Given a shift on their own day off that adds a compensatory day, which an approval can leave someone out of. */
    public function earnsDayOff(): bool
    {
        return $this->earns_day_off && $this->isOnOwnDayOff();
    }

    /** @param  Builder<RosterEntry>  $query  The same as {@see earnsDayOff()}. */
    public function scopeEarningDayOff(Builder $query): void
    {
        $query->where('earns_day_off', true)->whereNotNull('own_day_off')->whereNotNull('shift_type_id')->whereIn('status', self::HOLDS_SHIFT);
    }

    /** What the schedules write under the name of someone working on their own day off, or null for anyone else. */
    public function cutLabel(): ?string
    {
        return match (true) {
            ! $this->isOnShift() || ! $this->isOnOwnDayOff() => null,
            $this->own_day_off === self::REST => 'مقطوعة الراحة',
            default => 'مقطوعة الإجازة',
        };
    }

    /** The leave laid over the day by {@see Schedule::entries()}, or null. */
    public function leaveTaken(): ?LeaveRequest
    {
        return $this->relationLoaded('leave') ? $this->getRelation('leave') : null;
    }

    public function isOnLeave(): bool
    {
        return $this->status === self::STATUS_LEAVE || $this->leaveTaken() !== null;
    }

    /** Working the shift, and not on a leave approved after the schedule was. */
    public function isOnShift(): bool
    {
        return $this->isWorking() && ! $this->isOnLeave();
    }

    /** The day in one word: the shift's code, or off, leave or absent. */
    public function stateKey(): string
    {
        return match (true) {
            $this->isOnLeave() => self::STATUS_LEAVE,
            $this->isWorking() => $this->shiftType->code,
            $this->status === self::STATUS_ABSENT => self::STATUS_ABSENT,
            default => self::STATUS_OFF,
        };
    }

    /** The day as every schedule names it: the shift, the type of the leave, or the name of the day off. */
    public function stateLabel(): string
    {
        return match ($this->stateKey()) {
            self::STATUS_LEAVE => $this->leaveTaken()?->leaveType->label() ?? 'إجازة',
            self::STATUS_ABSENT => 'غياب',
            self::STATUS_OFF => $this->off_label ?? self::REST,
            default => $this->shiftType->name,
        };
    }

    /** The same in one word or a code of one or two characters, for a whole month on one page. */
    public function stateShort(): string
    {
        return match ($this->stateKey()) {
            self::STATUS_LEAVE => $this->leaveTaken()?->leaveType->shortLabel() ?? 'إجازة',
            self::STATUS_ABSENT => 'غ',
            self::STATUS_OFF => match ($this->off_label ?? self::REST) {
                self::REST => 'ر',
                self::CYCLE_DAY_OFF => 'ج',
                default => mb_substr((string) $this->off_label, 0, 3),
            },
            default => $this->shiftType->shortLabel(),
        };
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
