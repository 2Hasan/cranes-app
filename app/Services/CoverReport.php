<?php

namespace App\Services;

use App\Models\CoverAssignment;
use App\Models\Employee;
use Carbon\CarbonImmutable;

/**
 * Cover and overtime for every employee in one report: approved call-outs and hours in the period.
 */
class CoverReport
{
    /**
     * @return array{headings: list<string>, rows: list<list<string|int|float>>}
     */
    public function build(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $covers = CoverAssignment::query()
            ->approved()
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->get()
            ->groupBy('employee_id');

        $rows = Employee::query()
            ->orderBy('full_name')
            ->get()
            ->map(function (Employee $employee) use ($covers): array {
                $mine = $covers->get($employee->getKey(), collect());

                return [
                    (string) $employee->employee_number,
                    (string) $employee->full_name,
                    $mine->count(),
                    round((float) $mine->sum('hours'), 2),
                ];
            })
            ->values()
            ->all();

        return [
            'headings' => ['الرقم الوظيفي', 'الاسم', 'مرات التغطية', 'ساعات العمل الإضافي'],
            'rows' => $rows,
        ];
    }
}
