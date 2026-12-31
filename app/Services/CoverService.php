<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Models\CallSignUsage;
use App\Models\CoverAssignment;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Temporary cover of a shift by any active employee: checks at request time, roster entry on approval,
 * fair suggestions, and totals for the register. Leave and rest rules always block. A cover that clashes with
 * the employee's own shift goes ahead only when the requester confirms it.
 */
class CoverService
{
    public function __construct(
        private RestRuleEngine $rules,
        private RosterVersioner $versioner,
        private RosterSelection $selection,
        private PatternResolver $patterns,
        private AuditLogger $audit,
    ) {}

    public function request(
        Employee $employee,
        WorkGroup $group,
        ShiftType $shift,
        CarbonImmutable $day,
        string $reason,
        ?User $by = null,
        bool $overBaseSchedule = false,
    ): CoverAssignment {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب التكليف.']);
        }

        $hard = $this->hardConflicts($employee, $shift, $day);

        if ($hard !== []) {
            throw ValidationException::withMessages(['conflict' => $hard]);
        }

        $base = $this->baseScheduleConflicts($employee, $shift, $day);

        if ($base !== [] && ! $overBaseSchedule) {
            throw ValidationException::withMessages(['conflict' => $base]);
        }

        return DB::transaction(function () use ($employee, $group, $shift, $day, $reason, $by, $base): CoverAssignment {
            $cover = CoverAssignment::query()->create([
                'employee_id' => $employee->getKey(),
                'work_group_id' => $group->getKey(),
                'shift_type_id' => $shift->getKey(),
                'work_date' => $day->toDateString(),
                'hours' => round($shift->durationMinutes() / 60, 2),
                'reason' => $reason,
                'status' => CoverAssignment::STATUS_REQUESTED,
                'created_by' => $by?->getKey(),
            ]);

            $this->audit->record(
                action: 'cover.request',
                subject: $cover,
                after: ['base_schedule_conflicts' => $base],
                reason: $reason,
            );

            return $cover;
        });
    }

    /**
     * Approval puts the cover on the group's roster for that day as a cover entry.
     */
    public function approve(CoverAssignment $cover, User $by): CoverAssignment
    {
        if ($cover->status !== CoverAssignment::STATUS_REQUESTED) {
            throw ValidationException::withMessages(['status' => 'لا يمكن اعتماد تكليف بهذه الحالة.']);
        }

        $day = CarbonImmutable::instance($cover->work_date);
        $shift = $cover->shiftType;

        return DB::transaction(function () use ($cover, $by, $day, $shift): CoverAssignment {
            $roster = $this->selection->rosterFor($cover->work_group_id, $day);

            if ($roster === null) {
                throw ValidationException::withMessages(['roster' => 'لا يوجد جدول لهذه المجموعة يغطي هذا التاريخ.']);
            }

            $this->versioner->amend(
                $roster,
                $by,
                "تغطية معتمدة: {$cover->employee->full_name}",
                affects: fn (RosterVersion $version): bool => true,
                change: fn (RosterVersion $version) => $this->place($version, $cover, $shift, $day),
            );

            $cover->update([
                'status' => CoverAssignment::STATUS_APPROVED,
                'approved_by' => $by->getKey(),
                'approved_at' => now(),
            ]);

            $this->audit->record(action: 'cover.approve', subject: $cover, after: ['roster_version' => $roster->latestVersion()->version_no]);

            return $cover;
        });
    }

    /** Someone off that day in the same group covers in place of the day off; one already on a shift cannot. */
    private function place(RosterVersion $version, CoverAssignment $cover, ShiftType $shift, CarbonImmutable $day): void
    {
        $entry = RosterEntry::query()->firstOrNew([
            'roster_version_id' => $version->getKey(),
            'employee_id' => $cover->employee_id,
            'work_date' => $day->toDateString(),
        ]);

        if ($entry->isWorking()) {
            throw ValidationException::withMessages(['conflict' => sprintf(
                '%s له نوبة (%s) في جدول هذه المجموعة في نفس اليوم. اختر المجموعة التي تعمل على نوبة التغطية.',
                $cover->employee->full_name,
                $entry->shiftType->name,
            )]);
        }

        $start = CarbonImmutable::parse($day->toDateString().' '.$shift->starts_at);

        $entry->fill([
            'own_day_off' => $entry->exists ? $entry->ownDayOff() : $this->ownDayOff($cover->employee_id, $day),
            'shift_type_id' => $shift->getKey(),
            'off_label' => null,
            'status' => RosterEntry::STATUS_COVER,
            'source' => RosterEntry::SOURCE_COVER,
            'starts_at' => $start->toDateTimeString(),
            'ends_at' => $start->addMinutes($shift->durationMinutes())->toDateTimeString(),
        ])->save();
    }

    /** The name of the day off someone has on the roster of their own group, or null when they work that day. */
    private function ownDayOff(int $employeeId, CarbonImmutable $day): ?string
    {
        return RosterEntry::query()
            ->whereIn('roster_version_id', RosterVersion::currentIds())
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $day->toDateString())
            ->where('status', RosterEntry::STATUS_OFF)
            ->first()
            ?->ownDayOff();
    }

    public function reject(CoverAssignment $cover, User $by, string $reason): CoverAssignment
    {
        if ($cover->status !== CoverAssignment::STATUS_REQUESTED) {
            throw ValidationException::withMessages(['status' => 'لا يمكن رفض تكليف بهذه الحالة.']);
        }

        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الرفض.']);
        }

        $cover->update(['status' => CoverAssignment::STATUS_REJECTED, 'approved_by' => $by->getKey(), 'approved_at' => now()]);

        $this->audit->record(action: 'cover.reject', subject: $cover, reason: $reason);

        return $cover;
    }

    /**
     * Deletes a cover from the register. An approved one comes off the schedule in use at once, and off the changes that
     * wait on top of it, as its approval put it there. Whoever covered in their own group is back on their day off.
     */
    public function delete(CoverAssignment $cover, User $by): void
    {
        DB::transaction(function () use ($cover, $by): void {
            if ($cover->status === CoverAssignment::STATUS_APPROVED) {
                $this->takeOffRoster($cover, $by);

                CallSignUsage::query()
                    ->where('employee_id', $cover->employee_id)
                    ->where('work_group_id', $cover->work_group_id)
                    ->whereDate('work_date', $cover->work_date->toDateString())
                    ->delete();
            }

            $this->audit->record(action: 'cover.delete', subject: $cover, before: [
                'employee' => $cover->employee->full_name,
                'group' => $cover->group->name,
                'shift' => $cover->shiftType->name,
                'work_date' => $cover->work_date->toDateString(),
                'status' => $cover->status,
                'reason' => $cover->reason,
            ]);

            $cover->delete();
        });
    }

    private function takeOffRoster(CoverAssignment $cover, User $by): void
    {
        $day = CarbonImmutable::instance($cover->work_date);
        $roster = $this->selection->rosterFor($cover->work_group_id, $day);

        if ($roster === null) {
            return;
        }

        $dayOff = $this->dayOffInOwnGroup($cover, $day);
        $entry = fn (RosterVersion $version): Builder => RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->where('employee_id', $cover->employee_id)
            ->whereDate('work_date', $day->toDateString())
            ->where('status', RosterEntry::STATUS_COVER);

        $this->versioner->amend(
            $roster,
            $by,
            "حذف تغطية: {$cover->employee->full_name}",
            affects: fn (RosterVersion $version): bool => $entry($version)->exists(),
            change: fn (RosterVersion $version): int => $dayOff === null
                ? $entry($version)->delete()
                : $entry($version)->update([
                    'shift_type_id' => null,
                    'call_sign_id' => null,
                    'off_label' => $dayOff,
                    'own_day_off' => null,
                    'earns_day_off' => true,
                    'status' => RosterEntry::STATUS_OFF,
                    'source' => RosterEntry::SOURCE_PATTERN,
                    'starts_at' => null,
                    'ends_at' => null,
                ]),
        );
    }

    /** The name of the day off that a cover took the place of, or null for someone who is not in the group. */
    private function dayOffInOwnGroup(CoverAssignment $cover, CarbonImmutable $day): ?string
    {
        if ($cover->employee->groupOn($day)?->getKey() !== $cover->work_group_id) {
            return null;
        }

        $step = $this->patterns->plannedStepOn(
            $day,
            $this->patterns->patternsOf($cover->work_group_id),
            $cover->employee->patternOverrides()->with('version.steps')->get(),
        );

        return $step?->isOff() ? $step->off_label ?? RosterEntry::REST : RosterEntry::REST;
    }

    /**
     * Every reason this cover cannot go ahead as things stand: hard conflicts plus base-schedule clashes.
     *
     * @return list<string>
     */
    public function conflicts(Employee $employee, ShiftType $shift, CarbonImmutable $day): array
    {
        return [
            ...$this->hardConflicts($employee, $shift, $day),
            ...$this->baseScheduleConflicts($employee, $shift, $day),
        ];
    }

    /**
     * Reasons the cover is refused outright: inactive employee, approved leave, or a blocking rest rule.
     *
     * @return list<string>
     */
    public function hardConflicts(Employee $employee, ShiftType $shift, CarbonImmutable $day): array
    {
        $problems = [];

        if ($employee->status !== EmployeeStatus::Active) {
            $problems[] = 'الموظف غير فعّال.';
        }

        $onLeave = LeaveRequest::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('starts_on', '<=', $day->toDateString())
            ->whereDate('ends_on', '>=', $day->toDateString())
            ->exists();

        if ($onLeave) {
            $problems[] = 'الموظف في إجازة معتمدة في هذا التاريخ.';
        }

        $existing = CoverAssignment::query()
            ->where('employee_id', $employee->getKey())
            ->approved()
            ->whereDate('work_date', '>=', $day->subDay()->toDateString())
            ->whereDate('work_date', '<=', $day->addDay()->toDateString())
            ->with('shiftType')
            ->get();

        $shifts = $existing->map(fn (CoverAssignment $cover): array => $this->window($cover))
            ->push($this->windowFor($shift, $day))
            ->sortBy('start')
            ->values()
            ->all();

        foreach ($this->rules->check($shifts) as $finding) {
            if ($finding['severity'] === RestRuleEngine::SEVERITY_BLOCK) {
                $problems[] = $finding['message'];
            }
        }

        return $problems;
    }

    /**
     * A clash with the employee's own shift that day: their day-staff hours, or a shift on their group's roster.
     * Not a refusal: the requester can confirm the cover anyway.
     *
     * @return list<string>
     */
    public function baseScheduleConflicts(Employee $employee, ShiftType $shift, CarbonImmutable $day): array
    {
        $shiftStart = CarbonImmutable::parse($day->toDateString().' '.$shift->starts_at);
        $shiftEnd = $shiftStart->addMinutes($shift->durationMinutes());

        if ($employee->work_type === WorkType::Day) {
            $schedule = $employee->daySchedule;

            if ($schedule !== null && $schedule->worksOn($day)) {
                $window = $schedule->windowOn($day);

                if ($shiftStart->lt($window['end']) && $shiftEnd->gt($window['start'])) {
                    return ['يتعارض مع دوامه النهاري في نفس التاريخ.'];
                }
            }

            return [];
        }

        $group = $employee->groupOn($day);

        if ($group === null) {
            return [];
        }

        $version = $this->selection->rosterFor($group->getKey(), $day)?->latestVersion();

        if ($version === null) {
            return [];
        }

        $entries = RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', $day->toDateString())
            ->working()
            ->get();

        $clashes = $entries->contains(fn (RosterEntry $entry): bool => $shiftStart->lt($entry->ends_at) && $shiftEnd->gt($entry->starts_at));

        return $clashes ? ['يتعارض مع نوبته في الجدول في نفس التاريخ.'] : [];
    }

    /**
     * Candidates for a shift, fewest covers and hours this month first. Anyone who conflicts is left out.
     *
     * @return Collection<int, array{employee: Employee, count: int, hours: float}>
     */
    public function suggestions(WorkGroup $group, ShiftType $shift, CarbonImmutable $day, int $limit = 5): Collection
    {
        $monthStart = $day->startOfMonth()->toDateString();
        $monthEnd = $day->endOfMonth()->toDateString();

        return Employee::query()
            ->where('status', EmployeeStatus::Active)
            ->with('daySchedule')
            ->get()
            ->filter(fn (Employee $employee): bool => $this->conflicts($employee, $shift, $day) === [])
            ->map(function (Employee $employee) use ($monthStart, $monthEnd): array {
                $covers = CoverAssignment::query()
                    ->where('employee_id', $employee->getKey())
                    ->approved()
                    ->whereBetween('work_date', [$monthStart, $monthEnd]);

                return [
                    'employee' => $employee,
                    'count' => (clone $covers)->count(),
                    'hours' => (float) (clone $covers)->sum('hours'),
                ];
            })
            ->sortBy([['count', 'asc'], ['hours', 'asc']])
            ->take($limit)
            ->values();
    }

    /**
     * Call-outs and hours per employee for a month, for the register.
     *
     * @return Collection<int, object>
     */
    public function monthlyTotals(CarbonImmutable $month): Collection
    {
        return CoverAssignment::query()
            ->approved()
            ->whereBetween('work_date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->select('employee_id', DB::raw('COUNT(*) as call_outs'), DB::raw('SUM(hours) as hours'))
            ->groupBy('employee_id')
            ->orderByDesc('call_outs')
            ->with('employee')
            ->get();
    }

    /** @return array{start: CarbonImmutable, end: CarbonImmutable, code: string, label: string, date: string} */
    private function window(CoverAssignment $cover): array
    {
        return $this->windowFor($cover->shiftType, CarbonImmutable::instance($cover->work_date));
    }

    /** @return array{start: CarbonImmutable, end: CarbonImmutable, code: string, label: string, date: string} */
    private function windowFor(ShiftType $shift, CarbonImmutable $day): array
    {
        $start = CarbonImmutable::parse($day->toDateString().' '.$shift->starts_at);

        return [
            'start' => $start,
            'end' => $start->addMinutes($shift->durationMinutes()),
            'code' => $shift->code,
            'label' => $shift->name,
            'date' => $day->toDateString(),
        ];
    }
}
