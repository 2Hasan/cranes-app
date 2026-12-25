<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Filament\Pages\DailySheetPage;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\DailySheet;
use App\Services\EmployeePortal;
use App\Services\GroupMembership;
use App\Services\HrReport;
use App\Services\LeaveRequests;
use App\Services\PatternAssignments;
use App\Services\RosterApprover;
use App\Services\RosterGenerator;
use App\Services\RosterVersioner;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Changing the schedule from the shared daily sheet: swaps go on drafts, and publishing puts them on the sheet.
 */
class SharedSheetEditingTest extends TestCase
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
     * A group whose one member works the same shift every day, and its roster.
     *
     * @return array{0: Roster, 1: Employee}
     */
    private function groupOn(ShiftType $shift, string $group, string $member, int $days = 1, bool $published = true): array
    {
        $start = CarbonImmutable::parse(self::START);
        $workGroup = WorkGroup::factory()->create(['name' => $group]);
        $pattern = app(PatternAssignments::class)->savePattern(null, 'نمط '.$group, [['shift_type_id' => $shift->getKey(), 'off_label' => null]]);
        app(PatternAssignments::class)->assignGroup($workGroup, $pattern->versions()->firstOrFail(), $start, $start, $this->admin);

        $employee = Employee::factory()->create(['full_name' => $member, 'status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
        app(GroupMembership::class)->assign($employee, $workGroup, $start);

        $roster = app(RosterGenerator::class)->generate($workGroup, $start, $start->addDays($days - 1), $this->admin);

        if ($published) {
            app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin);
        }

        return [$roster, $employee];
    }

    private function entryId(Roster $roster, string $date = self::START): int
    {
        return $roster->latestVersion()->entries()->whereDate('work_date', $date)->firstOrFail()->getKey();
    }

    private function sheetPage(User $user): Testable
    {
        return Livewire::actingAs($user)->test(DailySheetPage::class)->set('dayDate', self::START);
    }

    /** @return list<string> The names on a shift of the sheet everyone sees. */
    private function sharedNames(ShiftType $shift): array
    {
        $shifts = app(DailySheet::class)->build(CarbonImmutable::parse(self::START))['shifts'];

        return array_column(collect($shifts)->firstWhere('name', $shift->name)['people'], 'name');
    }

    public function test_two_people_of_two_groups_are_swapped_and_the_shared_sheet_changes_only_when_published(): void
    {
        [$first] = $this->groupOn($this->day, 'المجموعة أ', 'أحمد النهاري');
        [$second] = $this->groupOn($this->lastNight, 'المجموعة ب', 'سالم الليلي');

        $page = $this->sheetPage($this->admin)
            ->callAction('edit')
            ->call('clickCell', $this->entryId($first))
            ->call('clickCell', $this->entryId($second))
            ->assertSee('تم التبديل');

        $this->assertSame(['أحمد النهاري'], $this->sharedNames($this->day));
        $this->assertSame(['سالم الليلي'], $this->sharedNames($this->lastNight));

        $page->callAction('approve')->assertHasNoActionErrors()->assertSet('editing', false);

        $this->assertSame(['سالم الليلي'], $this->sharedNames($this->day));
        $this->assertSame(['أحمد النهاري'], $this->sharedNames($this->lastNight));
    }

    public function test_the_last_swap_is_undone_before_it_is_published(): void
    {
        [$first] = $this->groupOn($this->day, 'المجموعة أ', 'أحمد النهاري');
        [$second] = $this->groupOn($this->lastNight, 'المجموعة ب', 'سالم الليلي');

        $this->sheetPage($this->admin)
            ->callAction('edit')
            ->call('clickCell', $this->entryId($first))
            ->call('clickCell', $this->entryId($second))
            ->call('undoLastSwap')
            ->assertSet('lastSwap', null);

        $this->assertSame($this->day->getKey(), RosterEntry::query()->findOrFail($this->entryId($first))->shift_type_id);
        $this->assertSame($this->lastNight->getKey(), RosterEntry::query()->findOrFail($this->entryId($second))->shift_type_id);
    }

    public function test_ending_the_edit_keeps_a_changed_draft_and_removes_an_unchanged_one(): void
    {
        [$first] = $this->groupOn($this->day, 'المجموعة أ', 'أحمد النهاري');
        [$second] = $this->groupOn($this->lastNight, 'المجموعة ب', 'سالم الليلي');

        $page = $this->sheetPage($this->admin)
            ->callAction('edit')
            ->call('clickCell', $this->entryId($first))
            ->call('clickCell', $this->entryId($second))
            ->call('undoLastSwap')
            ->callAction('stopEditing')
            ->assertDontSee('توجد تعديلات لم تُعتمد');

        $this->assertSame(2, RosterVersion::query()->count());

        $page->callAction('edit')
            ->call('clickCell', $this->entryId($first))
            ->call('clickCell', $this->entryId($second))
            ->callAction('stopEditing')
            ->assertSee('توجد تعديلات لم تُعتمد');

        $this->assertSame(4, RosterVersion::query()->count());
    }

    public function test_a_swap_that_breaks_rest_is_refused_and_starts_no_draft(): void
    {
        [$first] = $this->groupOn($this->day, 'المجموعة أ', 'أحمد النهاري', days: 2);
        [$second] = $this->groupOn($this->lastNight, 'المجموعة ب', 'سالم الليلي', days: 2);

        $this->sheetPage($this->admin)
            ->callAction('edit')
            ->call('clickCell', $this->entryId($first))
            ->call('clickCell', $this->entryId($second))
            ->assertNotified(Notification::make()->title('لم يتم التبديل')->body('أحمد النهاري يوم 5/1: الراحة بين النوبتين 0 ساعة، والحد الأدنى 10 ساعات. أحمد النهاري يوم 5/1: لا يجوز الانتقال من آخر ليل إلى نهار مباشرة.')->danger()->seconds(10));

        $this->assertSame(2, RosterVersion::query()->count());
    }

    public function test_publishing_refuses_all_the_drafts_when_one_has_warnings_and_no_reason(): void
    {
        [$first] = $this->groupOn($this->day, 'المجموعة أ', 'أحمد النهاري');
        [$second] = $this->groupOn($this->lastNight, 'المجموعة ب', 'سالم الليلي');
        app(PatternAssignments::class)->setMinimums($second->group, [$this->lastNight->getKey() => 1]);

        $page = $this->sheetPage($this->admin)
            ->callAction('edit')
            ->call('clickCell', $this->entryId($first))
            ->call('clickCell', $this->entryId($second))
            ->callAction('approve')
            ->assertHasActionErrors(['reason']);

        $this->assertFalse($first->latestVersion()->isApproved());
        $this->assertFalse($second->latestVersion()->isApproved());

        $page->setActionData(['reason' => 'تبديل متفق عليه'])->callMountedAction();

        $this->assertTrue($first->latestVersion()->isApproved());
        $this->assertTrue($second->latestVersion()->isApproved());
    }

    public function test_a_schedule_that_was_never_published_is_seen_only_while_editing(): void
    {
        $this->groupOn($this->day, 'المجموعة أ', 'أحمد النهاري', published: false);

        $this->sheetPage($this->admin)
            ->assertDontSee('أحمد النهاري')
            ->assertSee('توجد تعديلات لم تُعتمد')
            ->callAction('edit')
            ->assertSee('أحمد النهاري');
    }

    public function test_someone_who_only_views_employees_cannot_edit_the_sheet(): void
    {
        [$roster] = $this->groupOn($this->day, 'المجموعة أ', 'أحمد النهاري');
        $viewer = User::factory()->create(['is_active' => true]);
        $viewer->givePermissionTo('employees.view');

        $this->sheetPage($viewer)
            ->assertActionHidden('edit')
            ->call('clickCell', $this->entryId($roster))
            ->assertSet('swapFirst', null);
    }

    public function test_someone_who_cannot_approve_edits_the_sheet_but_does_not_publish_it(): void
    {
        $this->groupOn($this->day, 'المجموعة أ', 'أحمد النهاري', published: false);
        $planner = User::factory()->create(['is_active' => true]);
        $planner->givePermissionTo('rosters.manage');

        $this->sheetPage($planner)
            ->callAction('edit')
            ->assertSet('editing', true)
            ->assertActionHidden('approve');
    }

    public function test_a_swap_with_someone_on_leave_asks_first_and_cancels_the_leave(): void
    {
        [$first, $onLeave] = $this->groupOn($this->day, 'المجموعة أ', 'أحمد النهاري');
        [$second] = $this->groupOn($this->lastNight, 'المجموعة ب', 'سالم الليلي');
        $leave = $this->approveLeave($onLeave);

        $page = $this->sheetPage($this->admin)
            ->callAction('edit')
            ->call('clickCell', $this->entryId($first))
            ->call('clickCell', $this->entryId($second))
            ->assertActionMounted('confirmSwap');

        $this->assertSame(LeaveRequest::STATUS_APPROVED, $leave->fresh()->status);

        $page->callMountedAction()->assertSet('lastSwap', null);

        $this->assertSame(LeaveRequest::STATUS_CANCELLED, $leave->fresh()->status);
        $this->assertSame($this->lastNight->getKey(), RosterEntry::query()->findOrFail($this->entryId($first))->shift_type_id);
    }

    public function test_the_difference_between_two_versions_includes_a_leave(): void
    {
        [$roster, $employee] = $this->groupOn($this->day, 'المجموعة أ', 'أحمد النهاري');
        $published = $roster->latestVersion();
        $this->approveLeave($employee);

        $changes = app(RosterVersioner::class)->diff($published, $roster->latestVersion());

        $this->assertSame(['off:leave'], array_column($changes, 'after'));
    }

    public function test_a_shift_is_counted_once_when_its_roster_has_two_published_versions(): void
    {
        [$roster, $employee] = $this->groupOn($this->day, 'المجموعة أ', 'أحمد النهاري', days: 2);
        app(RosterApprover::class)->approve(app(RosterVersioner::class)->newDraft($roster, $this->admin, 'نسخة ثانية'), $this->admin);

        $from = CarbonImmutable::parse(self::START);
        $to = $from->addDay();

        $this->assertSame(2, app(LeaveRequests::class)->workingDays($employee, $from, $to));
        $this->assertSame(2, collect(app(HrReport::class)->rows($from, $to))->firstWhere('full_name', 'أحمد النهاري')['shifts']);
        $this->assertCount(2, app(EmployeePortal::class)->summary($employee, $from)['schedule']);
    }

    private function approveLeave(Employee $employee): LeaveRequest
    {
        $start = CarbonImmutable::parse(self::START);
        $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();
        $leave = app(LeaveRequests::class)->submit($employee, $annual, $start, $start, null, $this->admin);
        app(LeaveRequests::class)->approve($leave, $this->admin);

        return $leave;
    }
}
