<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeGroupAssignment;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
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
