<?php

namespace App\Exports;

use App\Models\Employee;
use App\Services\EmployeeReport;
use Carbon\CarbonImmutable;
use Maatwebsite\Excel\Concerns\FromArray;

/**
 * One employee's report as an Excel sheet: the employee and the figures first, then the day-by-day detail.
 */
class EmployeeReportExport implements FromArray
{
    public function __construct(
        private Employee $employee,
        private CarbonImmutable $from,
        private CarbonImmutable $to,
    ) {}

    /** @return list<list<string|int|float|null>> */
    public function array(): array
    {
        $report = app(EmployeeReport::class)->build($this->employee, $this->from, $this->to);
        $summary = $report['summary'];

        $rows = [
            ['الرقم الوظيفي', $report['employee']['number']],
            ['الاسم', $report['employee']['name']],
            ['المسمى الوظيفي', $report['employee']['job']],
            ['الإدارة', $report['employee']['department']],
            ['المجموعة', $report['employee']['group']],
            ['نوع الدوام', $report['employee']['workType']],
            ['الفترة', $report['period']['from'].' إلى '.$report['period']['to']],
            [],
            ['البند', 'القيمة'],
            ['أيام العمل', $summary['workDays']],
            ['عدد النوبات', $summary['shifts']],
            ['ساعات العمل', $summary['workHours']],
            ['ساعات العمل الإضافي', $summary['overtimeHours']],
            ['عدد مرات التغطية', $summary['covers']],
            ['الإجازات السنوية (أيام)', $summary['annualDays']],
            ['الإجازات المرضية (أيام)', $summary['sickDays']],
            ['بقية الإجازات (أيام)', $summary['otherLeaveDays']],
            ['الإجازات بالساعات', $summary['hourlyLeaveHours']],
            ['النقاط المكتسبة', $summary['pointsEarned']],
            ['المكافآت المعتمدة', $summary['rewardsApproved']],
            [],
            ['التاريخ', 'النوبة', 'الحالة'],
        ];

        foreach ($report['days'] as $day) {
            $rows[] = [$day['date'], $day['shift'], $day['status']];
        }

        return $rows;
    }
}
