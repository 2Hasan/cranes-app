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
        'system_username',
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
     * Creates or updates an employee. When a group is given, the employee is placed in it from the start date. Adding
     * the number of a deleted employee brings them back instead, as {@see bringBack()} does.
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
            $returning = $employee === null ? $this->bringBack($data, $reason) : null;

            if ($returning !== null) {
                $employee = $returning;
            } elseif ($employee === null) {
                $this->freeAccount($data);
                $employee = Employee::create($data);

                $this->audit->record(
                    action: 'employee.create',
                    subject: $employee,
                    after: $employee->only(self::AUDITED_FIELDS),
                    reason: $reason,
                );
            } else {
                $this->freeAccount($data, $employee);
                $this->freeNumber($data, $employee);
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

            if ($group !== null && $returning !== null) {
                $this->membership->resume($employee, $group, $groupStartsOn ?? now(), $reason);
            } elseif ($group !== null) {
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

    /** The deleted employee who holds a number, or null when it is free or belongs to someone still there. */
    public function deletedWithNumber(?string $number): ?Employee
    {
        return blank($number) ? null : Employee::onlyTrashed()->where('employee_number', $number)->first();
    }

    /**
     * Brings back the deleted employee who holds the number in the data, with their leaves and points. What the data
     * leaves empty stays as it was. Null when nobody deleted holds it.
     *
     * @param  array<string, mixed>  $data
     */
    public function bringBack(array $data, ?string $reason = null): ?Employee
    {
        return DB::transaction(function () use ($data, $reason): ?Employee {
            $employee = $this->deletedWithNumber($data['employee_number'] ?? null);

            if ($employee === null) {
                return null;
            }

            $this->freeAccount($data, $employee);
            $this->membership->endAll($employee, $employee->deleted_at);

            $before = $employee->only(self::AUDITED_FIELDS);
            $employee->fill(array_filter($data, filled(...)))->restore();

            $this->audit->record(
                action: 'employee.restore',
                subject: $employee,
                before: $before,
                after: $employee->only(self::AUDITED_FIELDS),
                reason: $reason,
            );

            return $employee;
        });
    }

    /**
     * An account belongs to one employee, and a deleted one keeps theirs until it is given to someone else.
     *
     * @param  array<string, mixed>  $data
     */
    private function freeAccount(array $data, ?Employee $for = null): void
    {
        $holder = blank($data['user_id'] ?? null) ? null : Employee::onlyTrashed()->where('user_id', $data['user_id'])->first();

        if ($holder !== null && ! $holder->is($for)) {
            $this->save(['user_id' => null], $holder, reason: 'رُبط الحساب بموظف آخر');
        }
    }

    /**
     * A deleted employee keeps their number until someone else is changed to it. Theirs then says that it was deleted.
     *
     * @param  array<string, mixed>  $data
     */
    private function freeNumber(array $data, Employee $for): void
    {
        $holder = $this->deletedWithNumber($data['employee_number'] ?? null);

        if ($holder !== null && ! $holder->is($for)) {
            $number = mb_substr($holder->employee_number, 0, 20)." محذوف {$holder->getKey()}";

            $this->save(['employee_number' => $number], $holder, reason: 'رقمه أُعطي لموظف آخر');
        }
    }

    /**
     * Soft-deletes an employee: the row and its history stay, but the employee leaves every list and is on no new
     * roster. Their group placement ends today. The reason is required and goes into the audit log.
     */
    public function delete(Employee $employee, string $reason): void
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الحذف.']);
        }

        DB::transaction(function () use ($employee, $reason): void {
            $cancelled = $this->membership->endAll($employee, now());

            $this->audit->record(
                action: 'employee.delete',
                subject: $employee,
                before: $employee->only(self::AUDITED_FIELDS),
                after: $cancelled === [] ? null : ['cancelled_placements' => $cancelled],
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
