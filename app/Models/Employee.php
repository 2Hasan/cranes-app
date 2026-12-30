<?php

namespace App\Models;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use Carbon\CarbonInterface;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

#[UseFactory(EmployeeFactory::class)]
class Employee extends Model
{
    /** @use HasFactory<EmployeeFactory> */
    use HasFactory, SoftDeletes;

    /** @var list<string> */
    protected $fillable = [
        'employee_number',
        'full_name',
        'job_title',
        'phone',
        'system_username',
        'department_id',
        'section_id',
        'work_type',
        'status',
        'start_date',
        'notes',
        'user_id',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'work_type' => WorkType::class,
            'status' => EmployeeStatus::class,
            'start_date' => 'date',
        ];
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<EmployeeGroupAssignment, $this> */
    public function groupAssignments(): HasMany
    {
        return $this->hasMany(EmployeeGroupAssignment::class);
    }

    /** @return HasMany<EmployeePatternOverride, $this> */
    public function patternOverrides(): HasMany
    {
        return $this->hasMany(EmployeePatternOverride::class);
    }

    /** @return HasOne<DaySchedule, $this> */
    public function daySchedule(): HasOne
    {
        return $this->hasOne(DaySchedule::class);
    }

    /** @return HasMany<LeaveRequest, $this> */
    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class)->chaperone('employee');
    }

    /** @return HasMany<LeaveLedgerEntry, $this> */
    public function leaveLedger(): HasMany
    {
        return $this->hasMany(LeaveLedgerEntry::class);
    }

    /** The group the employee belongs to on the given date, or null when unassigned. */
    public function groupOn(CarbonInterface $date): ?WorkGroup
    {
        $assignment = $this->groupAssignments()
            ->with('group')
            ->whereDate('starts_on', '<=', $date->toDateString())
            ->where(fn (Builder $query) => $query
                ->whereNull('ends_on')
                ->orWhereDate('ends_on', '>=', $date->toDateString()))
            ->first();

        return $assignment?->group;
    }

    /** @param  Builder<Employee>  $query */
    public function scopeShift(Builder $query): void
    {
        $query->where('work_type', WorkType::Shift);
    }

    /** @param  Builder<Employee>  $query */
    public function scopeDay(Builder $query): void
    {
        $query->where('work_type', WorkType::Day);
    }

    /** @param  Builder<Employee>  $query */
    public function scopeSearch(Builder $query, string $term): void
    {
        $query->where(fn (Builder $inner) => $inner
            ->where('full_name', 'like', "%{$term}%")
            ->orWhere('employee_number', 'like', "%{$term}%"));
    }
}
