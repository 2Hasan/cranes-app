<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Filament\Resources\Patterns\Pages\ManagePatterns;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Pattern;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\GroupMembership;
use App\Services\LeaveReport;
use App\Services\LeaveRequests;
use App\Services\PatternAssignments;
use App\Services\PointsService;
use App\Services\RosterApprover;
use App\Services\RosterGenerator;
use App\Services\RosterGrid;
use App\Services\RosterSuggester;
use App\Services\RosterVersioner;
use App\Services\TabularReportPdf;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class RosterAndLeaveWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-01-04';

    private User $admin;

    private ShiftType $day;

    private ShiftType $lastNight;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');

        $this->day = ShiftType::query()->where('code', 'day')->firstOrFail();
        $this->lastNight = ShiftType::query()->where('code', 'last_night')->firstOrFail();
    }

    /**
     * A group on the given pattern with a few shift workers, and its generated roster.
     *
     * @param  list<array{shift_type_id: ?int, off_label: ?string}>  $steps
     * @return array{0: Roster, 1: list<Employee>}
     */
    private function rosterFor(array $steps, int $people = 3, int $days = 2): array
    {
        $group = WorkGroup::factory()->create(['name' => 'مجموعة '.uniqid()]);
        $pattern = app(PatternAssignments::class)->savePattern(null, 'نمط '.uniqid(), $steps);
        $start = CarbonImmutable::parse(self::START);

        app(PatternAssignments::class)->assignGroup($group, $pattern->versions()->firstOrFail(), $start, $start, $this->admin);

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

    public function test_someone_who_worked_the_last_night_is_not_suggested_the_day_after(): void
    {
        [$roster] = $this->rosterFor([
            ['shift_type_id' => $this->lastNight->getKey(), 'off_label' => null],
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
        ]);

        $candidates = app(RosterSuggester::class)->candidates(
            $roster->latestVersion(),
            CarbonImmutable::parse(self::START)->addDay(),
            0,
        );

        $this->assertCount(0, $candidates);
    }

    public function test_someone_on_leave_or_on_a_day_shift_can_be_suggested_but_not_someone_off(): void
    {
        [$roster, $employees] = $this->rosterFor([
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
            ['shift_type_id' => null, 'off_label' => 'راحة'],
        ]);

        $day2 = CarbonImmutable::parse(self::START)->addDay();
        $this->entryOf($roster, $employees[1], $day2->toDateString())->update(['status' => RosterEntry::STATUS_LEAVE]);

        $suggested = app(RosterSuggester::class)
            ->candidates($roster->latestVersion(), $day2, $employees[0]->getKey())
            ->pluck('employee_id')
            ->all();

        $this->assertSame([$employees[1]->getKey()], $suggested);
    }

    public function test_an_approved_roster_cannot_be_deleted(): void
    {
        [$roster] = $this->rosterFor([['shift_type_id' => $this->day->getKey(), 'off_label' => null]]);

        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin);

        $this->expectException(ValidationException::class);

        app(RosterVersioner::class)->deleteDraft($roster->fresh(), $this->admin);
    }

    public function test_a_draft_roster_is_removed_with_its_entries(): void
    {
        [$roster] = $this->rosterFor([['shift_type_id' => $this->day->getKey(), 'off_label' => null]]);

        app(RosterVersioner::class)->deleteDraft($roster, $this->admin);

        $this->assertSame(0, Roster::query()->count());
        $this->assertSame(0, RosterEntry::query()->count());
    }

    public function test_two_clicks_on_the_roster_page_ask_to_swap_two_shifts(): void
    {
        [$roster, $employees] = $this->rosterFor([['shift_type_id' => $this->day->getKey(), 'off_label' => null]]);

        $first = $this->entryOf($roster, $employees[0], self::START)->getKey();
        $second = $this->entryOf($roster, $employees[1], self::START)->getKey();

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $roster->getKey()])
            ->call('toggleSwapMode')
            ->call('clickCell', $first)
            ->call('clickCell', $second)
            ->assertActionMounted('confirmSwap');
    }

    public function test_an_employee_leaves_a_group_from_the_given_date(): void
    {
        $group = WorkGroup::factory()->create(['name' => 'مجموعة '.uniqid()]);
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);

        app(GroupMembership::class)->assign($employee, $group, CarbonImmutable::parse('2027-01-01'));
        app(GroupMembership::class)->release($employee, $group, CarbonImmutable::parse('2027-02-01'), 'إخراج');

        $this->assertNotNull($employee->fresh()->groupOn(CarbonImmutable::parse('2027-01-31')));
        $this->assertNull($employee->fresh()->groupOn(CarbonImmutable::parse('2027-02-01')));
    }

    public function test_the_leave_report_counts_each_employee_by_kind(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();

        $request = app(LeaveRequests::class)->submit(
            $employee,
            $annual,
            CarbonImmutable::parse('2027-02-01'),
            CarbonImmutable::parse('2027-02-02'),
            null,
            $this->admin,
        );
        app(LeaveRequests::class)->approve($request, $this->admin);

        $report = app(LeaveReport::class)->build(CarbonImmutable::parse('2027-02-01'), CarbonImmutable::parse('2027-02-28'));
        $row = collect($report['rows'])->firstWhere(0, (string) $employee->employee_number);

        $this->assertSame(2, $row[2]);
    }

    public function test_a_pattern_used_by_a_group_is_not_deleted(): void
    {
        $pattern = app(PatternAssignments::class)->savePattern(null, 'مستخدم', [['shift_type_id' => $this->day->getKey(), 'off_label' => null]]);
        $group = WorkGroup::factory()->create(['name' => 'مجموعة '.uniqid()]);
        $start = CarbonImmutable::parse(self::START);

        app(PatternAssignments::class)->assignGroup($group, $pattern->versions()->firstOrFail(), $start, $start, $this->admin);

        Livewire::actingAs($this->admin)
            ->test(ManagePatterns::class)
            ->callTableAction('deletePattern', $pattern);

        $this->assertTrue(Pattern::query()->whereKey($pattern->getKey())->exists());
    }

    public function test_an_unused_pattern_is_deleted(): void
    {
        $pattern = app(PatternAssignments::class)->savePattern(null, 'غير مستخدم', [['shift_type_id' => $this->day->getKey(), 'off_label' => null]]);

        Livewire::actingAs($this->admin)
            ->test(ManagePatterns::class)
            ->callTableAction('deletePattern', $pattern);

        $this->assertFalse(Pattern::query()->whereKey($pattern->getKey())->exists());
    }

    public function test_the_shared_report_renders_as_a_pdf(): void
    {
        $pdf = app(TabularReportPdf::class)->render('تقرير', '2027-01-01 – 2027-01-31', ['الاسم', 'العدد'], [['أحمد', 2]]);

        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_a_pending_manual_addition_is_replaced_by_its_correction(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        $task = PointsTask::query()->where('source', 'manual')->firstOrFail();
        $points = app(PointsService::class);

        $old = $points->manual([$employee], $task, CarbonImmutable::parse('2027-01-04'), 'أولي', $this->admin)->first();

        $new = $points->correctManual($old, $task, CarbonImmutable::parse('2027-01-05'), 'مصححة', $this->admin);

        $this->assertSame(PointsLedgerEntry::STATUS_REJECTED, $old->fresh()->status);
        $this->assertSame(PointsLedgerEntry::STATUS_PENDING, $new->status);
        $this->assertSame('مصححة', $new->note);
    }

    public function test_the_day_view_lays_a_day_out_by_shift_with_the_leave_under_the_first(): void
    {
        [$roster, $employees] = $this->rosterFor([['shift_type_id' => $this->day->getKey(), 'off_label' => null]], 2);

        $this->entryOf($roster, $employees[1], self::START)->update(['status' => RosterEntry::STATUS_LEAVE]);

        $day = app(RosterGrid::class)->day($roster->latestVersion(), CarbonImmutable::parse(self::START));

        $cells = collect($day['lines'])->flatten(1)->filter()->values();
        $leave = $cells->firstWhere('status', RosterEntry::STATUS_LEAVE);

        $this->assertContains($this->day->name, $day['shifts']);
        $this->assertEqualsCanonicalizing(
            [$employees[0]->getKey(), $employees[1]->getKey()],
            $cells->pluck('employee_id')->all(),
        );
        $this->assertSame('إجازة', $leave['code']);
        $this->assertSame($leave['entry_id'], collect($day['lines'])->pluck(0)->filter()->last()['entry_id']);
    }

    public function test_the_roster_page_opens_the_day_view_and_can_show_the_whole_grid(): void
    {
        [$roster, $employees] = $this->rosterFor([['shift_type_id' => $this->day->getKey(), 'off_label' => null]], 2);

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $roster->getKey()])
            ->assertSet('gridMode', 'day')
            ->assertSee($employees[0]->full_name)
            ->set('gridMode', 'matrix')
            ->assertSet('gridMode', 'matrix')
            ->assertSee($employees[0]->full_name);
    }
}
