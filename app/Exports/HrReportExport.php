<?php

namespace App\Exports;

use App\Services\HrReport;
use Carbon\CarbonImmutable;
use Maatwebsite\Excel\Concerns\FromArray;

/**
 * The HR report as Excel. Columns follow the spec: the same figures as the screen, in the same order.
 */
class HrReportExport implements FromArray
{
    public function __construct(
        private CarbonImmutable $from,
        private CarbonImmutable $to,
    ) {}

    /** @return list<list<string|int|float>> */
    public function array(): array
    {
        $header = [
            'الرقم الوظيفي', 'الاسم', 'المسمى الوظيفي', 'الإدارة', 'القسم', 'المجموعة',
            'نوع الدوام', 'النداء اللاسلكي', 'عدد النوبات', 'أيام الإجازة', 'ساعات العمل الإضافي',
            'رصيد الإجازة السنوية',
        ];

        $rows = array_map(
            fn (array $row): array => [
                $row['employee_number'], $row['full_name'], $row['job_title'], $row['department'],
                $row['section'], $row['group'], $row['work_type'], $row['call_sign'], $row['shifts'],
                $row['leave_days'], $row['overtime_hours'], $row['annual_balance'],
            ],
            app(HrReport::class)->rows($this->from, $this->to),
        );

        return [$header, ...$rows];
    }
}
