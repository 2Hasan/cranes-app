<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\WorkGroup;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeService
{
    /** Fields that the audit log records for an employee. */
    private const AUDITED_FIELDS = [
        'employee_number',
        'full_name',
        'job_title',
        'phone',
        'department_id',
        'section_id',
        'work_type',
        'status',
        'start_date',
        'notes',
        'user_id',
    ];

    public function __construct(
        private AuditLogger $audit,
        private GroupMembership $membership,
    ) {}

    /**
     * Creates or updates an employee. When a group is given, the employee is placed in it from the start date.
     * Every change writes one audit entry with the changed fields before and after.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(
        array $data,
        ?Employee $employee = null,
        ?WorkGroup $group = null,
        ?CarbonInterface $groupStartsOn = null,
        ?string $reason = null,
    ): Employee {
        return DB::transaction(function () use ($data, $employee, $group, $groupStartsOn, $reason): Employee {
            if ($employee === null) {
                $employee = Employee::create($data);

                $this->audit->record(
                    action: 'employee.create',
                    subject: $employee,
                    after: $employee->only(self::AUDITED_FIELDS),
                    reason: $reason,
                );
            } else {
                $before = $employee->only(self::AUDITED_FIELDS);
                $employee->update($data);

                $this->audit->record(
                    action: 'employee.update',
                    subject: $employee,
                    before: $before,
                    after: $employee->only(self::AUDITED_FIELDS),
                    reason: $reason,
                );
            }

            if ($group !== null) {
                $this->membership->assign(
                    employee: $employee,
                    group: $group,
                    startsOn: $groupStartsOn ?? now(),
                    reason: $reason,
                );
            }

            return $employee;
        });
    }

    /**
     * Soft-deletes an employee: the row and its history stay, but the employee leaves every list and roster.
     * Open group placements end today. The reason is required and goes into the audit log.
     */
    public function delete(Employee $employee, string $reason): void
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الحذف.']);
        }

        DB::transaction(function () use ($employee, $reason): void {
            $employee->groupAssignments()
                ->whereNull('ends_on')
                ->whereDate('starts_on', '<=', now()->toDateString())
                ->update(['ends_on' => now()->toDateString()]);

            $this->audit->record(
                action: 'employee.delete',
                subject: $employee,
                before: $employee->only(self::AUDITED_FIELDS),
                reason: $reason,
            );

            $employee->delete();
        });
    }

    public function changeStatus(Employee $employee, EmployeeStatus $status, ?string $reason = null): Employee
    {
        return $this->save(['status' => $status], $employee, reason: $reason);
    }
}
