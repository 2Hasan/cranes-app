<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Exports\HrReportExport;
use App\Models\CallSign;
use App\Models\Employee;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\DailySheet;
use App\Services\DailySheetPdf;
use App\Services\GroupMembership;
use App\Services\PatternAssignments;
use App\Services\RosterGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        $sheet = app(DailySheet::class)->build(CarbonImmutable::parse(self::START));

        $dayShift = collect($sheet['shifts'])->firstWhere('name', 'نهار');
        $this->assertSame('سعد النهاري', $dayShift['people'][0]['name']);
        $this->assertSame('—', $dayShift['people'][0]['call_sign']);
        $this->assertSame(self::START, $sheet['date']);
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

    public function test_the_workforce_overview_widget_renders_for_a_supervisor(): void
    {
        $this->assertNotNull(CallSign::query()->where('code', 'س1')->first());

        $supervisor = User::factory()->create(['is_active' => true]);
        $supervisor->assignRole('supervisor');

        $this->actingAs($supervisor)->get('/admin')->assertOk();
    }
}
