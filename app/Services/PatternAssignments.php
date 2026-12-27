<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeePatternOverride;
use App\Models\GroupMinStaff;
use App\Models\GroupPattern;
use App\Models\Pattern;
use App\Models\PatternVersion;
use App\Models\RosterEntry;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves patterns (as new versions when they are in use), assigns them to groups and employees
 * from a future date, and stores the minimum staff per shift.
 */
class PatternAssignments
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * A day off saved without a name is «راحة» after a shift, and «إجازة شفت» after another day off.
     *
     * @param  list<array{shift_type_id: ?int, off_label: ?string}>  $steps
     */
    public function savePattern(?Pattern $pattern, string $name, array $steps, bool $active = true, ?User $by = null): Pattern
    {
        if ($steps === []) {
            throw ValidationException::withMessages(['steps' => 'النمط يحتاج خطوة واحدة على الأقل.']);
        }

        return DB::transaction(function () use ($pattern, $name, $steps, $active): Pattern {
            $pattern = $pattern ?? new Pattern;
            $pattern->fill(['name' => $name, 'is_active' => $active])->save();

            $latest = $pattern->versions()->orderByDesc('version_no')->first();
            $inUse = $latest !== null && (
                $latest->locked
                || GroupPattern::query()->where('pattern_version_id', $latest->getKey())->exists()
                || EmployeePatternOverride::query()->where('pattern_version_id', $latest->getKey())->exists()
            );

            if ($latest === null || $inUse) {
                $version = PatternVersion::query()->create([
                    'pattern_id' => $pattern->getKey(),
                    'version_no' => ($latest?->version_no ?? 0) + 1,
                ]);
            } else {
                $version = $latest;
                $version->steps()->delete();
            }

            $steps = array_values($steps);

            foreach ($steps as $index => $step) {
                $version->steps()->create([
                    'position' => $index + 1,
                    'shift_type_id' => $step['shift_type_id'] ?? null,
                    'off_label' => ($step['shift_type_id'] ?? null) === null ? (($step['off_label'] ?? null) ?: $this->dayOffName($steps, $index)) : null,
                ]);
            }

            $this->audit->record(action: 'pattern.save', subject: $pattern, after: [
                'name' => $name,
                'version' => $version->version_no,
                'steps' => count($steps),
            ]);

            return $pattern;
        });
    }

    /**
     * Puts a group on a pattern from a date. A date that has passed is refused, unless $forBegunPeriod says it is the
     * first day without an approved roster in a roster period that has begun.
     */
    public function assignGroup(WorkGroup $group, PatternVersion $version, CarbonImmutable $anchor, CarbonImmutable $startsOn, ?User $by = null, ?string $reason = null, bool $forBegunPeriod = false): GroupPattern
    {
        if (! $forBegunPeriod) {
            $this->refusePast($startsOn);
        }

        return DB::transaction(function () use ($group, $version, $anchor, $startsOn, $by, $reason): GroupPattern {
            // A group has one assignment per start date, so assigning again from the same date corrects it.
            $assignment = GroupPattern::query()
                ->where('work_group_id', $group->getKey())
                ->whereDate('starts_on', $startsOn->toDateString())
                ->first()
                ?? new GroupPattern(['work_group_id' => $group->getKey(), 'starts_on' => $startsOn->toDateString()]);

            $assignment->fill([
                'pattern_version_id' => $version->getKey(),
                'anchor_date' => $anchor->toDateString(),
                'created_by' => $by?->getKey(),
            ])->save();

            $this->audit->record(action: 'group.pattern', subject: $group, after: [
                'pattern_version' => $version->getKey(),
                'anchor' => $anchor->toDateString(),
                'starts_on' => $startsOn->toDateString(),
            ], reason: $reason);

            return $assignment;
        });
    }

    public function assignEmployee(Employee $employee, PatternVersion $version, CarbonImmutable $anchor, CarbonImmutable $startsOn, ?string $reason = null): EmployeePatternOverride
    {
        $this->refusePast($startsOn);

        return DB::transaction(function () use ($employee, $version, $anchor, $startsOn, $reason): EmployeePatternOverride {
            Employee::query()->whereKey($employee->getKey())->lockForUpdate()->first();

            $open = $employee->patternOverrides()
                ->whereDate('starts_on', '<=', $startsOn->toDateString())
                ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $startsOn->toDateString()))
                ->first();

            if ($open !== null) {
                if ($open->starts_on->gte($startsOn)) {
                    throw ValidationException::withMessages(['starts_on' => 'يوجد نمط خاص يبدأ في هذا التاريخ أو بعده.']);
                }

                $open->update(['ends_on' => $startsOn->copy()->subDay()->toDateString()]);
            }

            $override = EmployeePatternOverride::query()->create([
                'employee_id' => $employee->getKey(),
                'pattern_version_id' => $version->getKey(),
                'anchor_date' => $anchor->toDateString(),
                'starts_on' => $startsOn->toDateString(),
                'reason' => $reason,
            ]);

            $this->audit->record(action: 'employee.pattern', subject: $employee, after: [
                'pattern_version' => $version->getKey(),
                'starts_on' => $startsOn->toDateString(),
            ], reason: $reason);

            return $override;
        });
    }

    /**
     * @param  array<int, int>  $minimums  shift_type_id => minimum staff
     */
    public function setMinimums(WorkGroup $group, array $minimums): void
    {
        DB::transaction(function () use ($group, $minimums): void {
            foreach ($minimums as $shiftTypeId => $minimum) {
                GroupMinStaff::query()->updateOrCreate(
                    ['work_group_id' => $group->getKey(), 'shift_type_id' => $shiftTypeId],
                    ['minimum' => max(0, (int) $minimum)],
                );
            }

            $this->audit->record(action: 'group.minimums', subject: $group, after: $minimums);
        });
    }

    /** @param  list<array{shift_type_id: ?int, off_label: ?string}>  $steps */
    private function dayOffName(array $steps, int $index): string
    {
        // The cycle repeats, so the day before its first is its last.
        $before = $steps[$index === 0 ? count($steps) - 1 : $index - 1];

        return count($steps) > 1 && ($before['shift_type_id'] ?? null) === null ? RosterEntry::CYCLE_DAY_OFF : RosterEntry::REST;
    }

    /**
     * Changes from a future date only. The check uses the server's date in the app timezone.
     */
    private function refusePast(CarbonImmutable $startsOn): void
    {
        if ($startsOn->lt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['starts_on' => 'لا يمكن تطبيق النمط بتاريخ سابق.']);
        }
    }
}
