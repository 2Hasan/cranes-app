<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Exports\EmployeeReportExport;
use App\Exports\HrReportExport;
use App\Filament\Pages\DailySheetPage;
use App\Models\CallSign;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\DailySheet;
use App\Services\DailySheetPdf;
use App\Services\EmployeeReport;
use App\Services\GroupMembership;
use App\Services\HrReportPdf;
use App\Services\LeaveRequests;
use App\Services\PatternAssignments;
use App\Services\RosterApprover;
use App\Services\RosterGenerator;
use App\Services\SheetLayout;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WorkforceReportsTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-01-04';

    public function test_the_daily_sheet_lists_each_shift_with_its_people_and_call_signs(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $group = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        $day = ShiftType::query()->where('code', 'day')->firstOrFail();

        $pattern = app(PatternAssignments::class)->savePattern(null, 'يومي', [
            ['shift_type_id' => $day->getKey(), 'off_label' => null],
        ]);
        app(PatternAssignments::class)->assignGroup(
            $group,
            $pattern->versions()->firstOrFail(),
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START),
        );

        $employee = Employee::factory()->create(['full_name' => 'سعد النهاري', 'status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($employee, $group, CarbonImmutable::parse(self::START));

        app(RosterGenerator::class)->generate($group, CarbonImmutable::parse(self::START), CarbonImmutable::parse(self::START), $user);

        $empty = app(DailySheet::class)->build(CarbonImmutable::parse(self::START));
        $this->assertCount(SheetLayout::MIN_LINES, $empty['grid']);
        $this->assertNull($empty['grid'][0][0]);

        app(RosterApprover::class)->approve(RosterVersion::query()->firstOrFail(), $user);

        $sheet = app(DailySheet::class)->build(CarbonImmutable::parse(self::START));

        $dayShift = collect($sheet['shifts'])->firstWhere('name', 'نهار');
        $this->assertSame('سعد النهاري', $dayShift['people'][0]['name']);
        $this->assertSame('—', $dayShift['people'][0]['call_sign']);
        $this->assertSame('المجموعة أ', $dayShift['group']);
        $this->assertSame(self::START, $sheet['date']);

        $html = view('reports.daily-sheet-body', ['sheet' => $sheet])->render();
        $this->assertCount(SheetLayout::MIN_LINES, $sheet['grid']);
        $this->assertSame('سعد النهاري', $sheet['grid'][0][0]['name']);
        $this->assertStringContainsString('<th class="group">أ</th>', $html);
        $this->assertStringContainsString('سعد النهاري', $html);
    }

    public function test_an_approved_leave_is_listed_under_the_shifts(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $employee = Employee::factory()->create(['full_name' => 'فهد القحطاني', 'status' => EmployeeStatus::Active]);
        $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();

        $leave = app(LeaveRequests::class)->submit($employee, $annual, CarbonImmutable::parse(self::START), CarbonImmutable::parse(self::START), null, $user, []);
        app(LeaveRequests::class)->approve($leave, $user);

        $sheet = app(DailySheet::class)->build(CarbonImmutable::parse(self::START));

        $onLeave = collect($sheet['away'])->firstWhere('label', 'إجازة')['people'];

        $this->assertNull($sheet['grid'][0][0]);
        $this->assertSame(['فهد القحطاني'], array_column($onLeave, 'name'));
        $this->assertTrue($onLeave[0]['leave']);
        $this->assertSame('معتمدة', $onLeave[0]['code']);
    }

    public function test_an_archived_employee_still_shows_on_an_approved_day_sheet(): void
    {
        $employee = $this->approveOneDayRoster('ناصر المتقاعد');

        $employee->delete();

        $sheet = app(DailySheet::class)->build(CarbonImmutable::parse(self::START));

        $this->assertSame('ناصر المتقاعد', collect($sheet['shifts'])->firstWhere('name', 'نهار')['people'][0]['name']);
    }

    public function test_a_call_sign_prints_with_a_space_between_its_letter_and_number(): void
    {
        $this->approveOneDayRoster('سعد النهاري');

        $sign = CallSign::query()->create(['code' => 'ش7', 'sort_order' => 90, 'is_active' => true]);
        RosterEntry::query()->firstOrFail()->update(['call_sign_id' => $sign->getKey()]);

        $sheet = app(DailySheet::class)->build(CarbonImmutable::parse(self::START));

        $this->assertSame('ش 7', collect($sheet['shifts'])->firstWhere('name', 'نهار')['people'][0]['call_sign']);
    }

    /** One employee on the day shift for the start day, in a roster that is approved unless told not to be. */
    private function approveOneDayRoster(string $name, bool $approve = true): Employee
    {
        $user = User::factory()->create(['is_active' => true]);
        $group = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        $day = ShiftType::query()->where('code', 'day')->firstOrFail();

        $pattern = app(PatternAssignments::class)->savePattern(null, 'يومي', [
            ['shift_type_id' => $day->getKey(), 'off_label' => null],
        ]);
        app(PatternAssignments::class)->assignGroup(
            $group,
            $pattern->versions()->firstOrFail(),
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START),
        );

        $employee = Employee::factory()->create(['full_name' => $name, 'status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($employee, $group, CarbonImmutable::parse(self::START));

        app(RosterGenerator::class)->generate($group, CarbonImmutable::parse(self::START), CarbonImmutable::parse(self::START), $user);

        if ($approve) {
            app(RosterApprover::class)->approve(RosterVersion::query()->firstOrFail(), $user);
        }

        return $employee;
    }

    public function test_the_week_sheet_has_the_seven_days_from_the_chosen_day(): void
    {
        $this->approveOneDayRoster('سعد النهاري');

        $week = app(DailySheet::class)->week(CarbonImmutable::parse(self::START));

        $this->assertCount(7, $week);
        $this->assertSame(self::START, $week[0]['date']);
        $this->assertSame('2027-01-10', $week[6]['date']);
        $this->assertSame('سعد النهاري', $week[0]['grid'][0][0]['name']);
        $this->assertNull($week[1]['grid'][0][0]);
    }

    public function test_a_draft_roster_is_not_shared_on_the_week_sheet(): void
    {
        $this->approveOneDayRoster('سعد النهاري', approve: false);

        $week = app(DailySheet::class)->week(CarbonImmutable::parse(self::START));

        $this->assertNull($week[0]['grid'][0][0]);
    }

    public function test_the_shared_sheet_week_mode_shows_every_day_of_the_approved_week(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        $this->approveOneDayRoster('سعد النهاري');

        Livewire::actingAs($admin)
            ->test(DailySheetPage::class)
            ->set('data', ['date' => self::START])
            ->set('mode', 'week')
            ->assertSee('سعد النهاري')
            ->assertSee('10/1/2027');
    }

    public function test_the_shared_sheet_moves_a_week_at_a_time(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $component = Livewire::actingAs($admin)
            ->test(DailySheetPage::class)
            ->set('data', ['date' => self::START]);

        $component->call('moveWeek', 7);

        $this->assertSame('2027-01-11', $component->get('data')['date']);
    }

    public function test_the_week_sheet_pdf_is_produced(): void
    {
        $this->approveOneDayRoster('سعد النهاري');

        $this->assertStringStartsWith('%PDF', app(DailySheetPdf::class)->renderWeek(CarbonImmutable::parse(self::START)));
    }

    public function test_the_daily_sheet_pdf_is_produced_and_the_page_opens(): void
    {
        $pdf = app(DailySheetPdf::class)->render(CarbonImmutable::parse(self::START));

        $this->assertStringStartsWith('%PDF', $pdf);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $this->actingAs($admin)->get('/admin/daily-sheet-page')->assertOk();
    }

    public function test_the_hr_report_opens_and_exports_a_header_row(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $this->actingAs($admin)->get('/admin/hr-report-page')->assertOk();

        $export = new HrReportExport(CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-31'));

        $this->assertSame('الرقم الوظيفي', $export->array()[0][0]);
    }

    public function test_the_employee_report_summarises_the_period_and_opens_on_screen_and_in_excel(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $group = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        $day = ShiftType::query()->where('code', 'day')->firstOrFail();
        $pattern = app(PatternAssignments::class)->savePattern(null, 'يومي', [
            ['shift_type_id' => $day->getKey(), 'off_label' => null],
        ]);
        app(PatternAssignments::class)->assignGroup(
            $group,
            $pattern->versions()->firstOrFail(),
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START),
        );

        $employee = Employee::factory()->create(['full_name' => 'سعد النهاري', 'status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($employee, $group, CarbonImmutable::parse(self::START));
        app(RosterGenerator::class)->generate($group, CarbonImmutable::parse(self::START), CarbonImmutable::parse(self::START)->addDays(6), $admin);

        $report = app(EmployeeReport::class)->build($employee, CarbonImmutable::parse(self::START), CarbonImmutable::parse(self::START)->addDays(6));

        $this->assertSame(7, $report['summary']['workDays']);
        $this->assertSame(7, $report['summary']['shifts']);
        $this->assertGreaterThan(0, $report['summary']['workHours']);
        $this->assertSame('سعد النهاري', $report['employee']['name']);

        $export = (new EmployeeReportExport($employee, CarbonImmutable::parse(self::START), CarbonImmutable::parse(self::START)->addDays(6)))->array();
        $this->assertSame('سعد النهاري', $export[1][1]);

        $this->actingAs($admin)->get('/admin/employee-report')->assertOk();
    }

    public function test_the_hr_report_has_the_call_sign_and_the_leave_days_columns(): void
    {
        $header = (new HrReportExport(CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-31')))->array()[0];

        $this->assertContains('النداء اللاسلكي', $header);
        $this->assertContains('أيام الإجازة', $header);
    }

    public function test_the_roster_grid_lists_each_employee_with_a_cell_per_day(): void
    {
        $html = view('filament.rosters.grid', [
            'dates' => ['2027-01-04', '2027-01-05'],
            'rows' => [['name' => 'سعد النهاري', 'number' => '1001', 'cells' => ['نهار', 'راحة']]],
        ])->render();

        $this->assertStringContainsString('سعد النهاري', $html);
        $this->assertStringContainsString('راحة', $html);
    }

    public function test_the_hr_report_pdf_is_produced_and_the_export_action_is_reachable(): void
    {
        $pdf = app(HrReportPdf::class)->render(CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-31'));

        $this->assertStringStartsWith('%PDF', $pdf);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $this->actingAs($admin)->get('/admin/hr-report-page')->assertOk();
    }

    public function test_the_workforce_overview_widget_renders_for_a_supervisor(): void
    {
        $supervisor = User::factory()->create(['is_active' => true]);
        $supervisor->assignRole('supervisor');

        $this->actingAs($supervisor)->get('/admin')->assertOk();
    }
}
