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

    /** The name the cycle gives its last day off. It is not a leave anyone took. */
    public const CYCLE_DAY_OFF = 'إجازة';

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
            self::STATUS_OFF => $this->off_label ?? 'راحة',
            default => $this->shiftType->name,
        };
    }

    /** The label as people read it: the cycle's day off is told apart from the leaves people take. */
    public function stateTitle(): string
    {
        return $this->stateKey() === self::STATUS_OFF ? self::offTitle($this->stateLabel()) : $this->stateLabel();
    }

    public static function offTitle(string $label): string
    {
        return $label === self::CYCLE_DAY_OFF ? 'إجازة الدورة' : $label;
    }

    /** The same in one word or a code of one or two characters, for a whole month on one page. */
    public function stateShort(): string
    {
        return match ($this->stateKey()) {
            self::STATUS_LEAVE => $this->leaveTaken()?->leaveType->shortLabel() ?? 'إجازة',
            self::STATUS_ABSENT => 'غ',
            self::STATUS_OFF => match ($this->off_label ?? 'راحة') {
                'راحة' => 'ر',
                'إجازة' => 'ج',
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
