<?php

namespace App\Services;

use App\Enums\WorkType;
use App\Models\DaySchedule;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves an employee between the shift staff (placed in groups) and the day staff (a fixed daytime schedule).
 * The move takes effect from a date: a group placement that runs past that date stops the day before it,
 * and a move to shifts starts a new placement from it. Roster versions already approved are not rewritten.
 */
class WorkTypeMover
{
    public function __construct(
        private GroupMembership $membership,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array{starts_at: string, ends_at: string, working_weekdays: list<int|string>}  $schedule
     */
    public function toDay(Employee $employee, array $schedule, CarbonImmutable $effectiveOn, string $reason): Employee
    {
        if ($employee->work_type === WorkType::Day) {
            throw ValidationException::withMessages(['work_type' => 'الموظف نهاري ثابت بالفعل.']);
        }

        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب النقل.']);
        }

        return DB::transaction(function () use ($employee, $schedule, $effectiveOn, $reason): Employee {
            $before = $employee->work_type->value;

            $startsOnOrAfter = $employee->groupAssignments()
                ->whereDate('starts_on', '>=', $effectiveOn->toDateString())
                ->exists();

            if ($startsOnOrAfter) {
                throw ValidationException::withMessages([
                    'effective_on' => 'يوجد تعيين مجموعة يبدأ في هذا التاريخ أو بعده. اختر تاريخاً آخر.',
                ]);
            }

            $employee->groupAssignments()
                ->whereDate('starts_on', '<', $effectiveOn->toDateString())
                ->where(fn ($open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $effectiveOn->toDateString()))
                ->update(['ends_on' => $effectiveOn->subDay()->toDateString()]);

            $employee->update(['work_type' => WorkType::Day]);

            DaySchedule::query()->updateOrCreate(
                ['employee_id' => $employee->getKey()],
                [
                    'starts_at' => $schedule['starts_at'],
                    'ends_at' => $schedule['ends_at'],
                    'working_weekdays' => array_map('intval', $schedule['working_weekdays']),
                ],
            );

            $this->audit->record(
                action: 'staff.move_to_day',
                subject: $employee,
                before: ['work_type' => $before],
                after: ['work_type' => WorkType::Day->value, 'effective_on' => $effectiveOn->toDateString()],
                reason: $reason,
            );

            return $employee;
        });
    }

    public function toShift(Employee $employee, CarbonImmutable $effectiveOn, ?WorkGroup $group, string $reason, User $by): Employee
    {
        if ($employee->work_type === WorkType::Shift) {
            throw ValidationException::withMessages(['work_type' => 'الموظف في النوبات بالفعل.']);
        }

        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب النقل.']);
        }

        return DB::transaction(function () use ($employee, $effectiveOn, $group, $reason, $by): Employee {
            $before = $employee->work_type->value;

            $employee->update(['work_type' => WorkType::Shift]);

            if ($group !== null) {
                $this->membership->assign(
                    employee: $employee,
                    group: $group,
                    startsOn: $effectiveOn,
                    reason: $reason,
                    approver: $by,
                );
            }

            $this->audit->record(
                action: 'staff.move_to_shift',
                subject: $employee,
                before: ['work_type' => $before],
                after: [
                    'work_type' => WorkType::Shift->value,
                    'group' => $group?->name,
                    'effective_on' => $effectiveOn->toDateString(),
                ],
                reason: $reason,
            );

            return $employee;
        });
    }
}
