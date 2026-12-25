<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Services\EmployeeReport;
use App\Services\HrReport;
use App\Services\LeaveReport;
use App\Services\RosterEditor;
use App\Services\RosterVersioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * What a leave costs and how the reports count it. «موظف أ» is on day, first night, last night, rest, then the off day.
 */
class LeaveDaysInReportsTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    /** @return array{employee: int, hr: int, leave: int} The annual days each report gives from one day to another. */
    private function annualDays(Employee $employee, int $from, int $to): array
    {
        $period = [$this->start()->addDays($from), $this->start()->addDays($to)];

        return [
            'employee' => app(EmployeeReport::class)->build($employee, ...$period)['summary']['annualDays'],
            'hr' => collect(app(HrReport::class)->rows(...$period))->firstWhere('employee_number', $employee->employee_number)['leave_days'],
            'leave' => collect(app(LeaveReport::class)->build(...$period)['rows'])->firstWhere(0, $employee->employee_number)[2],
        ];
    }

    public function test_a_leave_past_the_end_of_the_roster_also_counts_the_days_the_roster_does_not_reach(): void
    {
        $this->publishedRosters();

        $leave = $this->approveLeave($this->employee('موظف أ'), 'annual', 2, 6);

        // The last night, then two days with no roster yet. The rest and the off day cost nothing.
        $this->assertSame(3, $leave->days);
    }

    public function test_a_leave_across_two_periods_is_split_between_them(): void
    {
        $this->publishedRosters();
        $employee = $this->employee('موظف أ');

        $this->approveLeave($employee, 'annual', 0, 2);

        $this->assertSame(['employee' => 1, 'hr' => 1, 'leave' => 1], $this->annualDays($employee, -3, 0));
        $this->assertSame(['employee' => 2, 'hr' => 2, 'leave' => 2], $this->annualDays($employee, 1, 4));
        $this->assertSame(['employee' => 3, 'hr' => 3, 'leave' => 3], $this->annualDays($employee, 0, 4));
    }

    public function test_the_employee_report_names_the_leave_and_the_day_off_of_the_cycle(): void
    {
        $this->publishedRosters();
        $employee = $this->employee('موظف أ');
        $this->approveLeave($employee, 'sick', 1, 1);

        $days = app(EmployeeReport::class)->build($employee, $this->start(), $this->start()->addDays(4))['days'];

        $this->assertSame(
            [['نهار', 'نوبة'], ['أول ليل', 'إجازة مرضية'], ['آخر ليل', 'نوبة'], ['راحة', 'راحة'], ['إجازة الدورة', 'راحة']],
            array_map(fn (array $day): array => [$day['shift'], $day['status']], $days),
        );
    }

    public function test_the_employee_report_leaves_out_a_change_that_is_not_approved_yet(): void
    {
        [$roster] = $this->publishedRosters();
        $draft = app(RosterVersioner::class)->draftEntry($this->entry($roster, 'موظف أ', 4), $this->admin, 'تعديل');
        app(RosterEditor::class)->setShift($draft, $this->shift('day'), 'تعديل');

        $summary = app(EmployeeReport::class)->build($this->employee('موظف أ'), $this->start(), $this->start()->addDays(4))['summary'];

        $this->assertSame(3, $summary['shifts']);
    }
}
