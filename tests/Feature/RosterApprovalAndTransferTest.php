<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Exports\RosterExport;
use App\Models\Employee;
use App\Models\GroupTransfer;
use App\Models\PatternVersion;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\GroupMembership;
use App\Services\GroupTransfers;
use App\Services\PatternAssignments;
use App\Services\RosterApprover;
use App\Services\RosterEditor;
use App\Services\RosterGenerator;
use App\Services\RosterGrid;
use App\Services\RosterReportPdf;
use App\Services\RosterVersioner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RosterApprovalAndTransferTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-01-04';

    private WorkGroup $alpha;

    private WorkGroup $beta;

    private Employee $employee;

    private User $user;

    private ShiftType $day;

    private ShiftType $firstNight;

    protected function setUp(): void
    {
        parent::setUp();

        $this->day = ShiftType::query()->where('code', 'day')->firstOrFail();
        $this->firstNight = ShiftType::query()->where('code', 'first_night')->firstOrFail();
        $this->user = User::factory()->create(['is_active' => true]);

        $this->alpha = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        $this->beta = WorkGroup::factory()->create(['name' => 'المجموعة ب']);

        $this->employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($this->employee, $this->alpha, CarbonImmutable::parse(self::START));

        $this->patternFor($this->alpha);
    }

    private function patternFor(WorkGroup $group): PatternVersion
    {
        $pattern = app(PatternAssignments::class)->savePattern(null, 'يوم وراحة '.$group->name, [
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
            ['shift_type_id' => null, 'off_label' => 'راحة'],
        ]);

        $version = $pattern->versions()->firstOrFail();

        app(PatternAssignments::class)->assignGroup(
            $group,
            $version,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START),
        );

        return $version;
    }

    private function draft(int $days = 4): Roster
    {
        return app(RosterGenerator::class)->generate(
            $this->alpha,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START)->addDays($days - 1),
            $this->user,
        );
    }

    public function test_approval_freezes_the_pattern_versions_the_roster_was_built_from(): void
    {
        $roster = $this->draft();
        $version = $roster->latestVersion();

        app(RosterApprover::class)->approve($version, $this->user);

        $this->assertTrue($version->fresh()->isApproved());
        $this->assertSame(1, PatternVersion::query()->where('locked', true)->count());
    }

    public function test_an_approved_version_is_changed_only_through_a_new_draft(): void
    {
        $roster = $this->draft();
        $approved = $roster->latestVersion();
        app(RosterApprover::class)->approve($approved, $this->user);

        $entry = RosterEntry::query()->where('roster_version_id', $approved->getKey())->whereDate('work_date', '2027-01-04')->firstOrFail();

        try {
            app(RosterEditor::class)->setShift($entry, $this->firstNight);
            $this->fail('An approved version was edited in place.');
        } catch (ValidationException) {
        }

        $draft = app(RosterVersioner::class)->newDraft($roster->fresh(), $this->user, 'تغيير نوبة الموظف');

        $this->assertSame(2, $draft->version_no);
        $this->assertSame($approved->entries()->count(), $draft->entries()->count());

        $copied = RosterEntry::query()->where('roster_version_id', $draft->getKey())->whereDate('work_date', '2027-01-04')->firstOrFail();
        app(RosterEditor::class)->setShift($copied, $this->firstNight);

        $changes = app(RosterVersioner::class)->diff($approved, $draft->fresh());

        $this->assertCount(1, $changes);
        $this->assertSame('2027-01-04', $changes[0]['date']);
        $this->assertSame($this->day->getKey(), (int) substr((string) $changes[0]['before'], strlen('shift:')));
    }

    public function test_filling_missing_days_builds_drafts_only_for_the_days_no_roster_covers(): void
    {
        $this->draft(4);

        $rosters = app(RosterGenerator::class)->fillMissing(
            $this->alpha,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START)->addDays(9),
            $this->user,
        );

        $this->assertCount(1, $rosters);
        $this->assertSame('2027-01-08', $rosters[0]->period_start->toDateString());
        $this->assertSame('2027-01-13', $rosters[0]->period_end->toDateString());
    }

    public function test_filling_a_period_that_is_fully_covered_is_refused(): void
    {
        $this->draft(4);

        $this->expectException(ValidationException::class);

        app(RosterGenerator::class)->fillMissing(
            $this->alpha,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START)->addDays(3),
            $this->user,
        );
    }

    public function test_a_transfer_moves_the_employee_from_a_future_date_and_clears_the_old_group_entries(): void
    {
        $roster = $this->draft();
        $version = $roster->latestVersion();

        $service = app(GroupTransfers::class);
        $effective = CarbonImmutable::parse('2027-01-06');

        $preview = $service->preview($this->employee, $this->beta, $effective);
        $this->assertSame('المجموعة أ', $preview['from']);
        $this->assertSame('المجموعة ب', $preview['to']);

        $transfer = $service->confirm($this->employee, $this->beta, $effective, 'تغطية نقص في المجموعة ب', false, $this->user);

        $this->assertInstanceOf(GroupTransfer::class, $transfer);
        $this->assertSame('المجموعة أ', $this->employee->fresh()->groupOn(CarbonImmutable::parse('2027-01-05'))?->name);
        $this->assertSame('المجموعة ب', $this->employee->fresh()->groupOn($effective)?->name);
        $this->assertSame(2, RosterEntry::query()->where('roster_version_id', $version->getKey())->where('employee_id', $this->employee->getKey())->whereDate('work_date', '<', '2027-01-06')->count());
        $this->assertSame(0, RosterEntry::query()->where('roster_version_id', $version->getKey())->where('employee_id', $this->employee->getKey())->whereDate('work_date', '>=', '2027-01-06')->count());
    }

    public function test_a_transfer_of_an_employee_on_an_approved_roster_creates_a_new_draft_for_the_old_group(): void
    {
        $roster = $this->draft();
        $approved = $roster->latestVersion();
        app(RosterApprover::class)->approve($approved, $this->user);

        app(GroupTransfers::class)->confirm(
            $this->employee,
            $this->beta,
            CarbonImmutable::parse('2027-01-06'),
            'نقل بعد الاعتماد',
            false,
            $this->user,
        );

        $latest = $roster->fresh()->latestVersion();

        $this->assertSame(2, $latest->version_no);
        $this->assertFalse($latest->isApproved());
        $this->assertSame(4, $approved->fresh()->entries()->count());
        $this->assertSame(2, $latest->entries()->where('employee_id', $this->employee->getKey())->count());
    }

    public function test_a_transfer_without_a_reason_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        app(GroupTransfers::class)->confirm(
            $this->employee,
            $this->beta,
            CarbonImmutable::parse('2027-01-06'),
            '',
            false,
            $this->user,
        );
    }

    public function test_the_pdf_and_the_grid_export_show_every_employee_and_day(): void
    {
        $roster = $this->draft(3);
        $version = $roster->latestVersion();

        $grid = app(RosterGrid::class)->build($version);

        $this->assertCount(3, $grid['dates']);
        $this->assertCount(1, $grid['rows']);
        $this->assertSame('المجموعة أ', $version->roster->group->name);

        $export = new RosterExport($version, app(RosterGrid::class));
        $rows = $export->array();

        $this->assertCount(2, $rows);
        $this->assertSame('الموظف', $rows[0][0]);

        $pdf = app(RosterReportPdf::class)->render($version);

        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_the_smart_transfer_page_opens_for_an_admin(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $this->actingAs($admin)->get('/admin/smart-transfer-page')->assertOk();
    }

    public function test_the_roster_approval_refuses_a_rest_block(): void
    {
        $pattern = app(PatternAssignments::class)->savePattern(null, 'آخر ليل ثم نهار', [
            ['shift_type_id' => ShiftType::query()->where('code', 'last_night')->value('id'), 'off_label' => null],
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
        ]);

        app(PatternAssignments::class)->assignGroup(
            $this->beta,
            $pattern->versions()->firstOrFail(),
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START),
        );

        $nightWorker = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($nightWorker, $this->beta, CarbonImmutable::parse(self::START));

        $roster = app(RosterGenerator::class)->generate(
            $this->beta,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START)->addDay(),
            $this->user,
        );

        $this->expectException(ValidationException::class);

        app(RosterApprover::class)->approve($roster->latestVersion(), $this->user);
    }
}
