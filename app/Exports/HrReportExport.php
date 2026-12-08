<?php

namespace App\Exports;

use App\Services\HrReport;
use Carbon\CarbonImmutable;
use Maatwebsite\Excel\Concerns\FromArray;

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
            'نوع الدوام', 'عدد النوبات', 'ساعات العمل الإضافي', 'رصيد الإجازة السنوية',
        ];

        $rows = array_map(
            fn (array $row): array => [
                $row['employee_number'], $row['full_name'], $row['job_title'], $row['department'],
                $row['section'], $row['group'], $row['work_type'], $row['shifts'],
                $row['overtime_hours'], $row['annual_balance'],
            ],
            app(HrReport::class)->rows($this->from, $this->to),
        );

        return [$header, ...$rows];
    }
}
