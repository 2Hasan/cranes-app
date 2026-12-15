<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Filament\Resources\DayStaff\Pages\ManageDayStaff;
use App\Filament\Resources\Employees\Pages\ManageEmployees;
use App\Filament\Resources\LeaveRequests\Pages\ManageLeaveRequests;
use App\Filament\Resources\Rosters\Pages\ManageRosters;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Filament\Resources\WorkGroups\Pages\ManageWorkGroups;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\CoverReport;
use App\Services\DailySheet;
use App\Services\GroupMembership;
use App\Services\LeaveCalendar;
use App\Services\LeaveLedger;
use App\Services\LeaveRequests;
use App\Services\PatternAssignments;
use App\Services\RosterApprover;
use App\Services\RosterEditor;
use App\Services\RosterGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * One test per item of the request list, so each item can be checked by name.
 */
class RequestChecklistTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-01-04';

    private User $admin;

    private ShiftType $day;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');

        $this->day = ShiftType::query()->where('code', 'day')->firstOrFail();
    }

    /**
     * A named group on the given pattern, its shift workers, and its generated draft roster.
     *
     * @param  list<array{shift_type_id: ?int, off_label: ?string}>  $steps
     * @return array{0: Roster, 1: list<Employee>}
     */
    private function draftRoster(array $steps, int $people, int $days, string $groupName = 'المجموعة أ'): array
    {
        $group = WorkGroup::factory()->create(['name' => $groupName]);
        $start = CarbonImmutable::parse(self::START);

        app(PatternAssignments::class)->assignGroup(
            $group,
            app(PatternAssignments::class)->savePattern(null, 'نمط '.uniqid(), $steps)->versions()->firstOrFail(),
            $start,
            $start,
            $this->admin,
        );

        $employees = [];

        for ($index = 0; $index < $people; $index++) {
            $employee = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
            app(GroupMembership::class)->assign($employee, $group, $start);
            $employees[] = $employee;
        }

        $roster = app(RosterGenerator::class)->generate($group, $start, $start->addDays($days - 1), $this->admin);

        return [$roster, $employees];
    }

    private function entryOf(Roster $roster, Employee $employee, string $date): RosterEntry
    {
        return RosterEntry::query()
            ->where('roster_version_id', $roster->latestVersion()->getKey())
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', $date)
            ->firstOrFail();
    }

    public function test_the_daily_sheet_shows_the_day_row_and_the_shift_headers_the_way_the_image_does(): void
    {
        [$roster] = $this->draftRoster([['shift_type_id' => $this->day->getKey(), 'off_label' => null]], people: 1, days: 1);
        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin);

        $start = CarbonImmutable::parse(self::START);
        $html = view('reports.daily-sheet-body', ['sheet' => app(DailySheet::class)->build($start)])->render();

        $this->assertStringContainsString('اليوم', $html);
        $this->assertStringContainsString($start->locale('ar')->translatedFormat('l'), $html);
        $this->assertStringContainsString('التاريخ', $html);
        $this->assertStringContainsString('4/1/2027', $html);
        $this->assertStringContainsString('نوبة نهار', $html);
        $this->assertStringContainsString('<th class="group">أ</th>', $html);
    }

    public function test_approving_a_roster_with_warnings_needs_a_written_reason(): void
    {
        [$roster] = $this->draftRoster([['shift_type_id' => $this->day->getKey(), 'off_label' => null]], people: 2, days: 1);
        $group = WorkGroup::query()->findOrFail($roster->work_group_id);
        app(PatternAssignments::class)->setMinimums($group, [$this->day->getKey() => 5]);

        try {
            app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin);
            $this->fail('Approval with warnings must need a reason.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin, 'تغطية الوردية بالاتفاق');

        $this->assertTrue($roster->latestVersion()->fresh()->isApproved());
        $this->assertTrue(DB::table('audit_logs')->where('action', 'roster.approve')->where('reason', 'تغطية الوردية بالاتفاق')->exists());
    }

    public function test_an_edit_that_adds_a_warning_needs_a_reason_and_is_recorded(): void
    {
        [$roster, $employees] = $this->draftRoster([
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
            ['shift_type_id' => null, 'off_label' => 'راحة'],
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
        ], people: 1, days: 7);

        $entry = $this->entryOf($roster, $employees[0], CarbonImmutable::parse(self::START)->addDays(3)->toDateString());

        try {
            app(RosterEditor::class)->setShift($entry, $this->day, null);
            $this->fail('Seven working days in a row need a written reason.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        app(RosterEditor::class)->setShift($entry->fresh(), $this->day, 'تغطية طارئة');

        $this->assertSame($this->day->getKey(), $entry->fresh()->shift_type_id);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'roster.rest_override')->where('reason', 'تغطية طارئة')->exists());
    }

    public function test_an_extra_leave_added_from_a_roster_cell_is_deducted_from_its_balance(): void
    {
        [$roster, $employees] = $this->draftRoster([['shift_type_id' => $this->day->getKey(), 'off_label' => null]], people: 1, days: 1);
        $extra = LeaveType::query()->where('code', 'extra')->firstOrFail();
        $before = app(LeaveLedger::class)->balance($employees[0], $extra);

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $roster->getKey()])
            ->mountAction('editCell', ['entry' => $this->entryOf($roster, $employees[0], self::START)->getKey()])
            ->setActionData([
                'action' => 'leave',
                'leave_type_id' => $extra->getKey(),
                'leave_from' => self::START,
                'leave_to' => self::START,
                'reason' => null,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame($before - 1, app(LeaveLedger::class)->balance($employees[0], $extra));
    }

    public function test_the_draft_is_created_from_the_roster_page_action(): void
    {
        $group = WorkGroup::factory()->create(['name' => 'المجموعة ب', 'is_active' => true]);
        app(PatternAssignments::class)->assignGroup(
            $group,
            app(PatternAssignments::class)->savePattern(null, 'نمط '.uniqid(), [['shift_type_id' => $this->day->getKey(), 'off_label' => null]])->versions()->firstOrFail(),
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START),
            $this->admin,
        );

        Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->callAction('generate', [
                'work_group_id' => $group->getKey(),
                'period_start' => self::START,
                'period_end' => self::START,
                'fill_missing' => false,
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('rosters', ['work_group_id' => $group->getKey()]);
    }

    public function test_the_group_members_action_adds_an_employee_and_removes_another(): void
    {
        $group = WorkGroup::factory()->create(['name' => 'المجموعة ج']);
        $start = CarbonImmutable::parse(self::START);

        $leaving = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
        app(GroupMembership::class)->assign($leaving, $group, CarbonImmutable::now()->subDays(30));

        $joining = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);

        Livewire::actingAs($this->admin)
            ->test(ManageWorkGroups::class)
            ->callTableAction('members', $group, [
                'remove_ids' => [$leaving->getKey()],
                'ends_on' => self::START,
                'employee_ids' => [$joining->getKey()],
                'starts_on' => self::START,
            ])
            ->assertHasNoTableActionErrors();

        $after = $start->addDay();
        $this->assertSame($group->getKey(), $joining->fresh()->groupOn($after)?->getKey());
        $this->assertNull($leaving->fresh()->groupOn($after));
    }

    public function test_the_unlinked_employees_filter_lists_only_people_without_a_group(): void
    {
        $group = WorkGroup::factory()->create(['name' => 'المجموعة د']);
        $start = CarbonImmutable::parse(self::START);

        $grouped = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
        app(GroupMembership::class)->assign($grouped, $group, CarbonImmutable::now()->subDays(30));

        $free = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);

        Livewire::actingAs($this->admin)
            ->test(ManageEmployees::class)
            ->filterTable('group', 'none')
            ->assertCanSeeTableRecords([$free])
            ->assertCanNotSeeTableRecords([$grouped]);
    }

    public function test_the_day_staff_page_has_no_attendance_recording_action(): void
    {
        Livewire::actingAs($this->admin)
            ->test(ManageDayStaff::class)
            ->assertTableActionDoesNotExist('attendance');
    }

    public function test_a_leave_request_can_be_deleted_from_the_leave_page(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
        $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();
        $leave = app(LeaveRequests::class)->submit($employee, $annual, CarbonImmutable::parse(self::START), CarbonImmutable::parse(self::START), null, $this->admin, []);

        Livewire::actingAs($this->admin)
            ->test(ManageLeaveRequests::class)
            ->callTableAction('deleteRequest', $leave);

        $this->assertFalse(LeaveRequest::query()->whereKey($leave->getKey())->exists());
    }

    public function test_the_leave_calendar_marks_a_day_over_the_group_limit(): void
    {
        $group = WorkGroup::factory()->create(['name' => 'المجموعة هـ', 'max_concurrent_leaves' => 0]);
        $start = CarbonImmutable::parse(self::START);

        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
        app(GroupMembership::class)->assign($employee, $group, $start);

        $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();
        $leave = app(LeaveRequests::class)->submit($employee, $annual, $start, $start, null, $this->admin, []);
        app(LeaveRequests::class)->approve($leave, $this->admin, 'اختبار حد التقويم');

        $month = app(LeaveCalendar::class)->month($start, $group);
        $days = collect($month['days'])->keyBy('date');

        $this->assertSame(0, $month['limit']);
        $this->assertTrue($days[self::START]['overLimit']);
        $this->assertFalse($days[$start->addDay()->toDateString()]['overLimit']);
    }

    public function test_the_cover_report_lists_every_employee_even_with_no_cover(): void
    {
        Employee::factory()->count(2)->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);

        $start = CarbonImmutable::parse(self::START);
        $report = app(CoverReport::class)->build($start, $start->addDays(6));

        $this->assertCount(Employee::query()->count(), $report['rows']);
    }

    public function test_assigning_a_shift_to_someone_on_approved_leave_cancels_that_leave(): void
    {
        $this->actingAs($this->admin);
        [$roster, $employees] = $this->draftRoster([['shift_type_id' => $this->day->getKey(), 'off_label' => null]], people: 1, days: 1);
        $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();
        $before = app(LeaveLedger::class)->balance($employees[0], $annual);

        $leave = app(LeaveRequests::class)->submit($employees[0], $annual, CarbonImmutable::parse(self::START), CarbonImmutable::parse(self::START), null, $this->admin, []);
        app(LeaveRequests::class)->approve($leave, $this->admin);

        $entry = $this->entryOf($roster, $employees[0], self::START);
        $this->assertSame(RosterEntry::STATUS_LEAVE, $entry->status);

        app(RosterEditor::class)->setShift($entry, $this->day, 'تغطية');

        $this->assertSame(LeaveRequest::STATUS_CANCELLED, $leave->fresh()->status);
        $this->assertSame(RosterEntry::STATUS_SCHEDULED, $entry->fresh()->status);
        $this->assertSame($before, app(LeaveLedger::class)->balance($employees[0], $annual));
    }

    public function test_a_swap_that_gives_a_leave_day_a_shift_cancels_that_leave(): void
    {
        $this->actingAs($this->admin);
        [$roster, $employees] = $this->draftRoster([['shift_type_id' => $this->day->getKey(), 'off_label' => null]], people: 2, days: 1);
        $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();

        $leave = app(LeaveRequests::class)->submit($employees[0], $annual, CarbonImmutable::parse(self::START), CarbonImmutable::parse(self::START), null, $this->admin, []);
        app(LeaveRequests::class)->approve($leave, $this->admin);

        $onLeave = $this->entryOf($roster, $employees[0], self::START);
        $working = $this->entryOf($roster, $employees[1], self::START);

        app(RosterEditor::class)->swap($onLeave, $working, 'تبديل');

        $this->assertSame(LeaveRequest::STATUS_CANCELLED, $leave->fresh()->status);
        $this->assertSame(RosterEntry::STATUS_SCHEDULED, $onLeave->fresh()->status);
    }

    public function test_a_change_that_breaks_rest_keeps_the_leave(): void
    {
        $this->actingAs($this->admin);
        $lastNight = ShiftType::query()->where('code', 'last_night')->firstOrFail();
        [$roster, $employees] = $this->draftRoster([
            ['shift_type_id' => $lastNight->getKey(), 'off_label' => null],
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
        ], people: 1, days: 2);
        $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();
        $nextDay = CarbonImmutable::parse(self::START)->addDay();

        $leave = app(LeaveRequests::class)->submit($employees[0], $annual, $nextDay, $nextDay, null, $this->admin, []);
        app(LeaveRequests::class)->approve($leave, $this->admin);

        $entry = $this->entryOf($roster, $employees[0], $nextDay->toDateString());

        try {
            app(RosterEditor::class)->setShift($entry, $this->day, 'محاولة');
            $this->fail('A last night followed by a day shift must be refused.');
        } catch (ValidationException) {
            // The rest rule refuses the change, as expected.
        }

        $this->assertSame(LeaveRequest::STATUS_APPROVED, $leave->fresh()->status);
        $this->assertSame(RosterEntry::STATUS_LEAVE, $entry->fresh()->status);
    }

    public function test_the_daily_sheet_has_no_supervisor_line_or_covers_box(): void
    {
        [$roster] = $this->draftRoster([['shift_type_id' => $this->day->getKey(), 'off_label' => null]], people: 1, days: 1);
        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin);

        $html = view('reports.daily-sheet-body', ['sheet' => app(DailySheet::class)->build(CarbonImmutable::parse(self::START))])->render();

        $this->assertStringNotContainsString('مشرف النوبة', $html);
        $this->assertStringNotContainsString('التغطيات', $html);
    }

    public function test_the_points_pages_use_the_new_wording(): void
    {
        $this->actingAs($this->admin)
            ->get('/admin/points-dashboard')
            ->assertOk()
            ->assertSee('إضافات بانتظار الاعتماد')
            ->assertSee('إضافة النقاط')
            ->assertDontSee('قيود بانتظار الاعتماد');
    }
}
