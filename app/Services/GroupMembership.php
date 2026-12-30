<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\EmployeeGroupAssignment;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GroupMembership
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * Places an employee in a group from the given date. Moving between groups is done by the smart transfer (phase 3).
     */
    public function assign(
        Employee $employee,
        WorkGroup $group,
        CarbonInterface $startsOn,
        ?string $reason = null,
        ?User $approver = null,
    ): EmployeeGroupAssignment {
        return DB::transaction(function () use ($employee, $group, $startsOn, $reason, $approver): EmployeeGroupAssignment {
            Employee::query()->whereKey($employee->getKey())->lockForUpdate()->first();

            $current = $employee->groupOn($startsOn);

            if ($current !== null) {
                throw ValidationException::withMessages([
                    'group' => 'الموظف في مجموعة بالفعل. النقل بين المجموعات يتم من شاشة النقل الذكي.',
                ]);
            }

            $laterAssignment = $employee->groupAssignments()
                ->whereDate('starts_on', '>=', $startsOn->toDateString())
                ->exists();

            if ($laterAssignment) {
                throw ValidationException::withMessages([
                    'starts_on' => 'يوجد تعيين لاحق لهذا الموظف في تاريخ مساوٍ أو أبعد.',
                ]);
            }

            $assignment = $employee->groupAssignments()->create([
                'work_group_id' => $group->getKey(),
                'starts_on' => $startsOn->toDateString(),
                'reason' => $reason,
                'approved_by' => $approver?->getKey(),
            ]);

            $this->audit->record(
                action: 'group.assign',
                subject: $employee,
                after: [
                    'group' => $group->name,
                    'starts_on' => $startsOn->toDateString(),
                ],
                reason: $reason,
            );

            return $assignment;
        });
    }

    /**
     * Places someone who was deleted and is back. Their old placement ended on the day they were deleted: the same
     * group carries on from it, and another one takes over from its own first day.
     */
    public function resume(Employee $employee, WorkGroup $group, CarbonInterface $startsOn, ?string $reason = null): EmployeeGroupAssignment
    {
        return DB::transaction(function () use ($employee, $group, $startsOn, $reason): EmployeeGroupAssignment {
            $last = $employee->groupAssignments()
                ->whereDate('starts_on', '<=', $startsOn->toDateString())
                ->whereDate('ends_on', '>=', $startsOn->toDateString())
                ->latest('starts_on')
                ->first();

            if ($last?->work_group_id === $group->getKey()) {
                $before = $last->ends_on->toDateString();
                $last->update(['ends_on' => null]);

                $this->audit->record(
                    action: 'group.resume',
                    subject: $employee,
                    before: ['group' => $group->name, 'ends_on' => $before],
                    after: ['group' => $group->name, 'ends_on' => null],
                    reason: $reason,
                );

                return $last;
            }

            // One that began that very day never had a day of its own.
            if ($last?->starts_on->toDateString() === $startsOn->toDateString()) {
                $last->delete();
            } elseif ($last !== null) {
                $last->update(['ends_on' => $startsOn->copy()->subDay()->toDateString()]);
            }

            return $this->assign($employee, $group, $startsOn, $reason);
        });
    }

    /**
     * Ends the placement of someone who is deleted on their last day. Those still to come never began, so they are
     * cancelled.
     *
     * @return list<string> The cancelled ones, each as its group and first day.
     */
    public function endAll(Employee $employee, CarbonInterface $lastDay): array
    {
        $employee->groupAssignments()
            ->whereDate('starts_on', '<=', $lastDay->toDateString())
            ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>', $lastDay->toDateString()))
            ->update(['ends_on' => $lastDay->toDateString()]);

        return $employee->groupAssignments()
            ->whereDate('starts_on', '>', $lastDay->toDateString())
            ->with('group')
            ->get()
            ->each(fn (EmployeeGroupAssignment $placement) => $placement->delete())
            ->map(fn (EmployeeGroupAssignment $placement): string => $placement->group->name.' من '.$placement->starts_on->toDateString())
            ->all();
    }

    /**
     * The shift workers whose first placement in a group is still to come, and begins after a day they could have been
     * on the roster. Someone hired by then, or on the day staff until then, is not one of them.
     *
     * @return Collection<int, EmployeeGroupAssignment>
     */
    public function lateJoiners(CarbonImmutable $from): Collection
    {
        return EmployeeGroupAssignment::query()
            ->whereDate('starts_on', '>', $from->max(CarbonImmutable::today())->toDateString())
            ->whereHas('group', fn (Builder $groups) => $groups->where('is_active', true))
            ->whereHas('employee', fn (Builder $employees) => $employees
                ->shift()
                ->where('status', EmployeeStatus::Active)
                ->whereDoesntHave('daySchedule'))
            ->whereNotExists(fn ($earlier) => $earlier
                ->from('employee_group_assignments as earlier')
                ->whereColumn('earlier.employee_id', 'employee_group_assignments.employee_id')
                ->whereColumn('earlier.starts_on', '<', 'employee_group_assignments.starts_on'))
            ->with(['employee', 'group'])
            ->get()
            ->filter(fn (EmployeeGroupAssignment $placement): bool => $this->couldStart($placement, $from)->lt($placement->starts_on))
            ->sortBy(fn (EmployeeGroupAssignment $placement): string => $placement->employee->full_name)
            ->values();
    }

    /**
     * Moves the placements of the late joiners to the given day, or to the day they were hired when that is later.
     *
     * @return int How many people were moved.
     */
    public function bringForward(CarbonImmutable $from): int
    {
        return DB::transaction(function () use ($from): int {
            $late = $this->lateJoiners($from);

            foreach ($late as $placement) {
                $before = $placement->starts_on->toDateString();
                $placement->update(['starts_on' => $this->couldStart($placement, $from)->toDateString()]);

                $this->audit->record(
                    action: 'group.bring_forward',
                    subject: $placement->employee,
                    before: ['starts_on' => $before],
                    after: ['starts_on' => $placement->starts_on->toDateString()],
                    reason: 'إضافة إلى الجدول من بدايته',
                );
            }

            return $late->count();
        });
    }

    private function couldStart(EmployeeGroupAssignment $placement, CarbonImmutable $from): CarbonImmutable
    {
        $hired = $placement->employee->start_date;

        return $hired === null ? $from : CarbonImmutable::instance($hired)->max($from);
    }

    /**
     * Takes an employee out of a group from the given date. The placement ends the day before that date.
     */
    public function release(Employee $employee, WorkGroup $group, CarbonInterface $effectiveOn, ?string $reason = null): void
    {
        DB::transaction(function () use ($employee, $group, $effectiveOn, $reason): void {
            $placement = $employee->groupAssignments()
                ->where('work_group_id', $group->getKey())
                ->whereDate('starts_on', '<=', $effectiveOn->toDateString())
                ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $effectiveOn->toDateString()))
                ->first();

            if ($placement === null) {
                throw ValidationException::withMessages(['group' => 'الموظف ليس في هذه المجموعة في ذلك التاريخ.']);
            }

            if ($placement->starts_on->toDateString() >= $effectiveOn->toDateString()) {
                throw ValidationException::withMessages(['starts_on' => 'بدأ تعيين الموظف في هذه المجموعة في نفس التاريخ. اختر تاريخاً لاحقاً.']);
            }

            $placement->update(['ends_on' => $effectiveOn->subDay()->toDateString()]);

            $this->audit->record(
                action: 'group.release',
                subject: $employee,
                before: ['group' => $group->name],
                after: ['ends_on' => $placement->ends_on->toDateString()],
                reason: $reason,
            );
        });
    }
}
