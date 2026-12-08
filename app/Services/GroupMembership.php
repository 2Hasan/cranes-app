<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeGroupAssignment;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonInterface;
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
}
