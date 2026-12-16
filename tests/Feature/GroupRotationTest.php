<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Exports\RosterExport;
use App\Filament\Pages\DailySheetPage;
use App\Filament\Resources\Rosters\Pages\ManageRosters;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Filament\Widgets\WorkforceOverview;
use App\Models\CallSign;
use App\Models\CoverAssignment;
use App\Models\Employee;
use App\Models\EmployeeCallSignPin;
use App\Models\GroupPattern;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Pattern;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\DailySheet;
use App\Services\GroupMembership;
use App\Services\LeaveRequests;
use App\Services\PatternAssignments;
use App\Services\RosterApprover;
use App\Services\RosterChecker;
use App\Services\RosterEditor;
use App\Services\RosterGenerator;
use App\Services\RosterGrid;
use App\Services\RosterReportPdf;
use App\Services\RosterSelection;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Groups that rotate day by day: day, first night, last night, rest, off, and the roster that shows them together.
 */
class GroupRotationTest extends TestCase
{
    use RefreshDatabase;

    /** A Tuesday. */
    private const START = '2027-01-05';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    private function start(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::START);
    }

    private function shift(string $code): ShiftType
    {
        return ShiftType::query()->where('code', $code)->firstOrFail();
    }

    /** Day, first night, last night, rest, off. */
    private function cycle(): Pattern
    {
        return Pattern::query()->where('name', 'دورة المجموعة')->first()
            ?? app(PatternAssignments::class)->savePattern(null, 'دورة المجموعة', [
                ['shift_type_id' => $this->shift('day')->getKey(), 'off_label' => null],
                ['shift_type_id' => $this->shift('first_night')->getKey(), 'off_label' => null],
                ['shift_type_id' => $this->shift('last_night')->getKey(), 'off_label' => null],
                ['shift_type_id' => null, 'off_label' => 'راحة'],
                ['shift_type_id' => null, 'off_label' => 'إجازة'],
            ]);
    }

    private function follow(WorkGroup $group, Pattern $pattern, int $daysLater = 0): void
    {
        app(PatternAssignments::class)->assignGroup(
            $group,
            $pattern->versions()->firstOrFail(),
            $this->start()->addDays($daysLater),
            $this->start(),
            $this->admin,
        );
    }

    /** A group on the cycle, one day behind the previous one for each step of $daysLater, with one member. */
    private function group(string $letter, int $daysLater = 0): WorkGroup
    {
        $group = WorkGroup::factory()->create(['name' => 'المجموعة '.$letter]);
        $this->follow($group, $this->cycle(), $daysLater);
        $this->member($group, 'موظف '.$letter);

        return $group;
    }

    private function member(WorkGroup $group, string $name): Employee
    {
        $employee = Employee::factory()->create([
            'full_name' => $name,
            'status' => EmployeeStatus::Active,
            'work_type' => WorkType::Shift,
        ]);
        app(GroupMembership::class)->assign($employee, $group, $this->start());

        return $employee;
    }

    private function generate(WorkGroup $group, int $days = 5): Roster
    {
        return app(RosterGenerator::class)->generate($group, $this->start(), $this->start()->addDays($days - 1), $this->admin);
    }

    /** @return list<WorkGroup> Five groups, each a day behind the one before it. */
    private function fiveGroups(): array
    {
        return array_map(
            fn (string $letter, int $daysLater): WorkGroup => $this->group($letter, $daysLater),
            ['أ', 'ب', 'ج', 'د', 'هـ'],
            range(0, 4),
        );
    }

    /** @return list<Roster> The five groups' rosters for the first five days. */
    private function allRosters(): array
    {
        $this->fiveGroups();

        return app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin)['rosters'];
    }

    private function callSign(string $code, int $order): CallSign
    {
        return CallSign::query()->create(['code' => $code, 'sort_order' => $order, 'is_active' => true]);
    }

    public function test_a_pattern_assigned_again_from_the_same_date_replaces_the_earlier_one(): void
    {
        $group = WorkGroup::factory()->create();
        $wrong = app(PatternAssignments::class)->savePattern(null, 'خطأ', [['shift_type_id' => $this->shift('day')->getKey(), 'off_label' => null]]);
        $this->follow($group, $wrong);
        $this->follow($group, $this->cycle());
        $this->member($group, 'موظف أ');

        $labels = app(RosterGrid::class)->build($this->generate($group)->latestVersion())['rows'][0]['cells'];

        $this->assertSame(['نهار', 'أول ليل', 'آخر ليل', 'راحة', 'إجازة'], $labels);
    }

    public function test_a_shift_is_headed_by_the_group_that_works_it_and_by_none_when_empty(): void
    {
        $group = $this->group('أ');

        $day = app(RosterGrid::class)->day($this->generate($group)->latestVersion(), $this->start());

        $this->assertSame(['أ', '', ''], $day['groups']);
        $this->assertSame(['راحة' => [], 'إجازة' => []], $this->away($day));
    }

    public function test_all_groups_are_generated_together_and_one_day_shows_who_is_on_each_shift_and_who_is_off(): void
    {
        $this->fiveGroups();

        $result = app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin);

        $this->assertCount(5, $result['rosters']);
        $this->assertSame([], $result['skipped']);

        $viewed = $result['rosters'][0];
        $versions = app(RosterSelection::class)->alongside($viewed, $this->start(), $this->start()->addDays(4));
        $days = app(RosterGrid::class)->week($viewed->latestVersion(), $this->start(), $this->start()->addDays(4), $versions);

        // Tuesday: أ on days, هـ on the first night, د on the last night, ج resting and ب off.
        $this->assertSame(['أ', 'هـ', 'د'], $days[0]['groups']);
        $this->assertSame(['راحة' => ['موظف ج'], 'إجازة' => ['موظف ب']], $this->away($days[0]));
        // Wednesday: every group has moved one step on.
        $this->assertSame(['ب', 'أ', 'هـ'], $days[1]['groups']);
    }

    public function test_generating_all_groups_again_keeps_the_drafts_and_says_why_a_group_was_left_out(): void
    {
        $this->group('أ');
        $empty = WorkGroup::factory()->create(['name' => 'المجموعة ب']);
        $this->follow($empty, $this->cycle());

        $first = app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin);
        $second = app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin);

        $this->assertSame(1, Roster::query()->count());
        $this->assertSame([$first['rosters'][0]->getKey()], array_map(fn (Roster $roster): int => $roster->getKey(), $second['rosters']));
        $this->assertSame(['المجموعة أ', 'المجموعة ب'], array_keys($second['skipped']));
    }

    public function test_the_days_before_anyone_joins_are_reported_as_without_names(): void
    {
        $group = WorkGroup::factory()->create();
        $this->follow($group, $this->cycle());
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
        app(GroupMembership::class)->assign($employee, $group, $this->start()->addDays(2));

        $blank = app(RosterGenerator::class)->blankDays($this->generate($group));

        $this->assertSame(['2027-01-05', '2027-01-06'], $blank);
    }

    public function test_the_create_button_offers_all_groups(): void
    {
        $this->fiveGroups();

        Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->callAction('generate', [
                'work_group_id' => 'all',
                'period_start' => self::START,
                'period_end' => '2027-01-09',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(5, Roster::query()->count());
    }

    public function test_the_roster_page_shows_every_group(): void
    {
        $rosters = $this->allRosters();

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $rosters[0]->getKey()])
            ->assertSee('موظف أ')
            ->assertSee('موظف ب')
            ->assertSee('موظف هـ')
            ->set('gridMode', 'matrix')
            ->assertSee('المجموعة أ')
            ->assertSee('موظف هـ');
    }

    public function test_the_whole_grid_gives_each_group_a_line_with_its_cycle(): void
    {
        $rosters = $this->allRosters();

        $versions = app(RosterSelection::class)->alongside($rosters[0], $this->start(), $this->start()->addDays(4));
        $grid = app(RosterGrid::class)->interactive($rosters[0]->latestVersion(), $versions);

        $this->assertSame(['نهار', 'أول ليل', 'آخر ليل', 'راحة', 'إجازة'], $grid['summaries']['أ']);
        $this->assertSame(['إجازة', 'نهار', 'أول ليل', 'آخر ليل', 'راحة'], $grid['summaries']['ب']);
        $this->assertSame(['أ', 'ب', 'ج', 'د', 'هـ'], array_column($grid['rows'], 'group'));
    }

    public function test_two_groups_are_swapped_from_one_roster_page(): void
    {
        $rosters = $this->allRosters();
        $entry = fn (Roster $roster): RosterEntry => $roster->latestVersion()->entries()->whereDate('work_date', self::START)->firstOrFail();

        // أ is on days and ب is off on the first day.
        $onDays = $entry($rosters[0]);
        $off = $entry($rosters[1]);

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $rosters[0]->getKey()])
            ->call('clickCell', $onDays->getKey())
            ->call('clickCell', $off->getKey())
            ->assertSee('تم التبديل');

        $this->assertNull($onDays->fresh()->shift_type_id);
        $this->assertSame($this->shift('day')->getKey(), $off->fresh()->shift_type_id);
    }

    public function test_a_cycle_that_rests_between_the_last_night_and_the_next_day_shift_can_be_approved(): void
    {
        $version = $this->generate($this->group('أ'), 11)->latestVersion();

        $this->assertSame([], app(RosterChecker::class)->check($version)['findings']);
    }

    public function test_every_shown_draft_is_approved_with_one_action(): void
    {
        $rosters = $this->allRosters();

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $rosters[0]->getKey()])
            ->callAction('approve', ['reason' => 'اعتماد الدورة'])
            ->assertHasNoActionErrors();

        $this->assertSame(0, RosterVersion::query()->where('status', RosterVersion::STATUS_DRAFT)->count());
    }

    public function test_call_signs_rotate_in_their_listed_order_when_a_group_has_no_sequence(): void
    {
        $second = $this->callSign('س2', 2);
        $first = $this->callSign('س1', 1);
        $group = $this->group('أ');

        $signs = $this->generate($group, 3)->latestVersion()->entries()->orderBy('work_date')->pluck('call_sign_id')->all();

        $this->assertSame([$first->getKey(), $second->getKey(), $first->getKey()], $signs);
    }

    public function test_a_pinned_call_sign_is_used_without_a_sequence_and_without_a_list(): void
    {
        $group = WorkGroup::factory()->create();
        $this->follow($group, $this->cycle());
        $employee = $this->member($group, 'مثبت');
        $pinned = CallSign::query()->create(['code' => 'س9', 'sort_order' => 9, 'is_active' => false]);
        EmployeeCallSignPin::query()->create(['employee_id' => $employee->getKey(), 'call_sign_id' => $pinned->getKey(), 'enabled' => true]);

        $version = $this->generate($group, 1)->latestVersion();

        $this->assertSame($pinned->getKey(), $version->entries()->firstOrFail()->call_sign_id);
    }

    public function test_someone_moved_from_rest_onto_a_shift_gets_a_call_sign(): void
    {
        $this->callSign('س1', 1);
        $group = $this->group('أ');
        $version = $this->generate($group)->latestVersion();
        $resting = $version->entries()->whereDate('work_date', '2027-01-09')->firstOrFail();

        app(RosterEditor::class)->setShift($resting, $this->shift('day'), 'تغطية');

        $this->assertNotNull($resting->fresh()->call_sign_id);
    }

    public function test_call_signs_added_after_the_draft_are_spread_on_it_with_one_action(): void
    {
        $group = $this->group('أ');
        $roster = $this->generate($group);
        $this->callSign('س1', 1);

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $roster->getKey()])
            ->callAction('callSigns');

        $this->assertSame(3, $roster->latestVersion()->entries()->whereNotNull('call_sign_id')->count());
    }

    /** @return array<string, mixed> The roster page's day, as it shows every group. */
    private function day(Roster $viewed, int $offset = 0): array
    {
        $date = $this->start()->addDays($offset);

        return app(RosterGrid::class)->day($viewed->latestVersion(), $date, app(RosterSelection::class)->alongside($viewed, $date, $date));
    }

    /**
     * @param  array<string, mixed>  $day
     * @return array<string, list<string>> The names under each column of those not on a shift.
     */
    private function away(array $day): array
    {
        return collect($day['away'])
            ->mapWithKeys(fn (array $column): array => [$column['label'] => array_column($column['people'], 'name')])
            ->all();
    }

    private function entry(Roster $roster, string $name, int $offset = 0): RosterEntry
    {
        return $roster->latestVersion()->entries()
            ->whereDate('work_date', $this->start()->addDays($offset)->toDateString())
            ->whereHas('employee', fn ($employees) => $employees->where('full_name', $name))
            ->firstOrFail();
    }

    private function date(int $offset): string
    {
        return $this->start()->addDays($offset)->toDateString();
    }

    private function rosterPage(Roster $roster): Testable
    {
        return Livewire::actingAs($this->admin)->test(ViewRoster::class, ['record' => $roster->getKey()]);
    }

    /** @return list<WorkGroup> Five groups with a member each and no pattern at all. */
    private function groupsWithoutPatterns(): array
    {
        return array_map(function (string $letter): WorkGroup {
            $group = WorkGroup::factory()->create(['name' => 'المجموعة '.$letter]);
            $this->member($group, 'موظف '.$letter);

            return $group;
        }, ['أ', 'ب', 'ج', 'د', 'هـ']);
    }

    /**
     * @param  list<WorkGroup>  $groups
     * @param  list<int>  $places  One for each group, in the same order.
     * @return array<int, int>
     */
    private function places(array $groups, array $places): array
    {
        return array_combine(array_map(fn (WorkGroup $group): int => $group->getKey(), $groups), $places);
    }

    /** @param  array<string, mixed>  $data */
    private function createForAll(array $data = []): Testable
    {
        return Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->callAction('generate', [
                'work_group_id' => 'all',
                'period_start' => self::START,
                'period_end' => $this->date(4),
                ...$data,
            ])
            ->assertHasNoActionErrors();
    }

    public function test_those_on_rest_and_leave_are_listed_by_name_under_the_shifts(): void
    {
        $day = $this->day($this->allRosters()[0]);

        $this->assertSame(['راحة' => ['موظف ج'], 'إجازة' => ['موظف ب']], $this->away($day));
        $this->assertEqualsCanonicalizing(
            ['موظف أ', 'موظف د', 'موظف هـ'],
            array_column(array_filter(array_merge(...$day['lines'])), 'name'),
        );
    }

    public function test_a_leave_approved_before_the_roster_is_made_is_on_it(): void
    {
        $group = $this->group('أ');
        $leave = app(LeaveRequests::class)->submit(
            Employee::query()->where('full_name', 'موظف أ')->firstOrFail(),
            LeaveType::query()->where('code', 'annual')->firstOrFail(),
            $this->start(),
            $this->start(),
            null,
            $this->admin,
        );
        app(LeaveRequests::class)->approve($leave, $this->admin, 'استثناء');

        $roster = $this->generate($group);

        $this->assertSame(RosterEntry::STATUS_LEAVE, $this->entry($roster, 'موظف أ')->status);
        $this->assertSame(RosterEntry::STATUS_SCHEDULED, $this->entry($roster, 'موظف أ', 1)->status);
        $this->assertSame(['موظف أ'], $this->away($this->day($roster))['إجازة']);
    }

    public function test_a_picked_person_is_moved_to_a_shift_nobody_is_on_and_back_with_undo(): void
    {
        $roster = $this->generate($this->group('أ'));
        $entry = $this->entry($roster, 'موظف أ');

        $page = $this->rosterPage($roster)
            ->assertDontSeeHtml('wire:click="moveHere')
            ->call('clickCell', $entry->getKey())
            ->assertSeeHtml('wire:click="moveHere')
            ->call('moveHere', self::START, $this->shift('first_night')->getKey())
            ->assertSee('تم النقل');

        $this->assertSame($this->shift('first_night')->getKey(), $entry->fresh()->shift_type_id);

        $page->call('undoLastSwap');

        $this->assertSame($this->shift('day')->getKey(), $entry->fresh()->shift_type_id);
    }

    public function test_moving_someone_on_leave_asks_first_and_cancels_the_leave(): void
    {
        $group = $this->group('أ');
        $leave = app(LeaveRequests::class)->submit(
            Employee::query()->where('full_name', 'موظف أ')->firstOrFail(),
            LeaveType::query()->where('code', 'annual')->firstOrFail(),
            $this->start(),
            $this->start(),
            null,
            $this->admin,
        );
        app(LeaveRequests::class)->approve($leave, $this->admin, 'استثناء');
        $roster = $this->generate($group);
        $entry = $this->entry($roster, 'موظف أ');

        $page = $this->rosterPage($roster)
            ->call('clickCell', $entry->getKey())
            ->call('moveHere', self::START, $this->shift('day')->getKey())
            ->assertActionMounted('confirmMove');

        $this->assertSame(RosterEntry::STATUS_LEAVE, $entry->fresh()->status);

        $page->setActionData(['reason' => 'يحتاجه العمل'])->callMountedAction();

        $this->assertSame(RosterEntry::STATUS_SCHEDULED, $entry->fresh()->status);
        $this->assertSame(LeaveRequest::STATUS_CANCELLED, $leave->fresh()->status);
    }

    public function test_a_resting_person_is_moved_onto_a_shift_and_a_worker_to_the_off_day(): void
    {
        $roster = $this->generate($this->group('أ'));
        $resting = $this->entry($roster, 'موظف أ', 4);
        $working = $this->entry($roster, 'موظف أ');

        $this->rosterPage($roster)
            ->call('clickCell', $resting->getKey())
            ->call('moveHere', $this->date(4), $this->shift('day')->getKey())
            ->call('clickCell', $working->getKey())
            ->call('moveHere', self::START, null, 'إجازة');

        $this->assertSame($this->shift('day')->getKey(), $resting->fresh()->shift_type_id);
        $this->assertNull($working->fresh()->shift_type_id);
        $this->assertSame(RosterEntry::STATUS_OFF, $working->fresh()->status);
        $this->assertSame('إجازة', $working->fresh()->off_label);
    }

    public function test_someone_moved_onto_another_groups_shift_gets_a_call_sign_nobody_there_has(): void
    {
        $first = $this->callSign('س1', 1);
        $second = $this->callSign('س2', 2);
        $rosters = $this->allRosters();
        $entry = $this->entry($rosters[0], 'موظف أ');
        // Each group counts from the first sign, so هـ on the first night has it too.
        $this->assertSame($first->getKey(), $entry->call_sign_id);

        $page = $this->rosterPage($rosters[0])
            ->call('clickCell', $entry->getKey())
            ->call('moveHere', self::START, $this->shift('first_night')->getKey());

        $this->assertSame($second->getKey(), $entry->fresh()->call_sign_id);

        $page->call('undoLastSwap');

        $this->assertSame($first->getKey(), $entry->fresh()->call_sign_id);
    }

    public function test_a_move_stays_on_the_same_day_and_follows_the_rest_rules(): void
    {
        $roster = $this->generate($this->group('أ'));
        $first = $this->entry($roster, 'موظف أ');
        // The fourth day is the rest after the last night.
        $afterNight = $this->entry($roster, 'موظف أ', 3);

        $this->rosterPage($roster)
            ->call('clickCell', $first->getKey())
            ->call('moveHere', $this->date(1), $this->shift('last_night')->getKey())
            ->call('clearSwapFirst')
            ->call('clickCell', $afterNight->getKey())
            ->call('moveHere', $this->date(3), $this->shift('day')->getKey());

        $this->assertSame($this->shift('day')->getKey(), $first->fresh()->shift_type_id);
        $this->assertNull($afterNight->fresh()->shift_type_id);
    }

    public function test_swapping_with_someone_on_the_off_day_keeps_the_name_of_that_day(): void
    {
        $rosters = $this->allRosters();
        $onDays = $this->entry($rosters[0], 'موظف أ');
        $off = $this->entry($rosters[1], 'موظف ب');

        $this->rosterPage($rosters[0])
            ->call('clickCell', $onDays->getKey())
            ->call('clickCell', $off->getKey());

        $this->assertSame('إجازة', $onDays->fresh()->off_label);
        $this->assertSame($this->shift('day')->getKey(), $off->fresh()->shift_type_id);
    }

    public function test_a_move_from_rest_to_the_off_day_on_the_shared_sheet_is_kept_as_a_change(): void
    {
        $roster = $this->generate($this->group('أ'));
        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin);

        Livewire::actingAs($this->admin)
            ->test(DailySheetPage::class)
            ->set('data', ['date' => $this->date(3)])
            ->callAction('edit')
            ->call('clickCell', $this->entry($roster, 'موظف أ', 3)->getKey())
            ->call('moveHere', $this->date(3), null, 'إجازة')
            ->callAction('stopEditing');

        $this->assertFalse($roster->fresh()->latestVersion()->isApproved());
        $this->assertSame('إجازة', $this->entry($roster->fresh(), 'موظف أ', 3)->off_label);
    }

    public function test_the_shared_sheet_names_those_on_rest_and_leave(): void
    {
        foreach ($this->allRosters() as $roster) {
            app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin, 'اعتماد');
        }

        $sheet = app(DailySheet::class)->build($this->start());

        $this->assertSame(['راحة' => ['موظف ج'], 'إجازة' => ['موظف ب']], $this->away($sheet));
        $this->assertStringContainsString('موظف ج', view('reports.daily-sheet-body', ['sheet' => $sheet])->render());
    }

    public function test_creating_for_all_groups_places_them_on_the_cycle_without_any_pattern(): void
    {
        $this->groupsWithoutPatterns();

        $this->createForAll();

        $day = $this->day(Roster::query()->orderBy('id')->firstOrFail());
        $this->assertSame(['أ', 'ب', 'ج'], $day['groups']);
        $this->assertSame(['راحة' => ['موظف د'], 'إجازة' => ['موظف هـ']], $this->away($day));
    }

    public function test_the_chosen_first_day_places_win_over_the_earlier_ones(): void
    {
        $groups = $this->fiveGroups();

        // ب moves to the first night and هـ to the off day, so they trade places.
        $this->createForAll(['places' => $this->places($groups, [1, 2, 4, 3, 5])]);

        $day = $this->day(Roster::query()->orderBy('id')->firstOrFail());
        $this->assertSame(['أ', 'ب', 'د'], $day['groups']);
        $this->assertSame(['راحة' => ['موظف ج'], 'إجازة' => ['موظف هـ']], $this->away($day));
    }

    public function test_keeping_the_places_does_not_assign_the_patterns_again(): void
    {
        $this->fiveGroups();
        $before = GroupPattern::query()->orderBy('id')->pluck('updated_at', 'id')->all();

        $this->createForAll();

        $this->assertEquals($before, GroupPattern::query()->orderBy('id')->pluck('updated_at', 'id')->all());
    }

    public function test_existing_drafts_are_made_again_only_when_asked(): void
    {
        $old = array_map(fn (Roster $roster): int => $roster->getKey(), $this->allRosters());
        $groups = WorkGroup::query()->orderBy('name')->get()->all();
        $second = $groups[1];
        // ب joins أ on the day shift.
        $places = $this->places($groups, [1, 1, 4, 3, 2]);

        $this->createForAll(['places' => $places]);
        $this->assertEqualsCanonicalizing($old, Roster::query()->pluck('id')->all());

        $this->createForAll(['places' => $places, 'replace_drafts' => true]);

        $this->assertSame(5, Roster::query()->count());
        $this->assertEmpty(array_intersect($old, Roster::query()->pluck('id')->all()));
        $own = Roster::query()->where('work_group_id', $second->getKey())->firstOrFail();
        $this->assertSame('نهار', $this->entry($own, 'موظف ب')->shiftType->name);
    }

    /** A group whose pattern and only member both take effect on $today, counting the cycle from the start day. */
    private function groupAddedOn(string $today, ?string $hiredOn = null): WorkGroup
    {
        CarbonImmutable::setTestNow($today.' 10:00');

        $group = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        app(PatternAssignments::class)->assignGroup($group, $this->cycle()->versions()->firstOrFail(), $this->start(), CarbonImmutable::today(), $this->admin);

        $employee = Employee::factory()->create(['full_name' => 'موظف أ', 'status' => EmployeeStatus::Active, 'start_date' => $hiredOn]);
        app(GroupMembership::class)->assign($employee, $group, CarbonImmutable::today());

        return $group;
    }

    public function test_someone_added_to_their_first_group_today_is_on_the_whole_roster(): void
    {
        $roster = $this->generate($this->groupAddedOn('2027-01-07'));

        $this->assertSame([], app(RosterGenerator::class)->blankDays($roster));
        $this->assertSame('نهار', $this->entry($roster, 'موظف أ')->shiftType->name);

        CarbonImmutable::setTestNow();
    }

    public function test_someone_hired_during_the_period_is_on_it_from_their_first_day_of_work(): void
    {
        $roster = $this->generate($this->groupAddedOn('2027-01-07', hiredOn: '2027-01-07'));

        $this->assertSame(['2027-01-05', '2027-01-06'], app(RosterGenerator::class)->blankDays($roster));

        CarbonImmutable::setTestNow();
    }

    public function test_the_roster_opens_on_today_when_it_is_inside_the_period(): void
    {
        $roster = $this->generate($this->group('أ'));
        CarbonImmutable::setTestNow('2027-01-07 10:00');

        $this->rosterPage($roster)->assertSet('dayDate', '2027-01-07');

        CarbonImmutable::setTestNow();
    }

    public function test_creating_again_adds_the_missing_people_and_keeps_what_was_edited(): void
    {
        $rosters = $this->allRosters();
        $edited = $this->entry($rosters[0], 'موظف أ');
        app(RosterEditor::class)->setShift($edited, $this->shift('first_night'), 'تعديل');
        $this->member($rosters[0]->group, 'موظف جديد');

        $this->createForAll();

        $this->assertSame(5, Roster::query()->count());
        $this->assertSame(5, $rosters[0]->latestVersion()->entries()->whereHas('employee', fn ($employees) => $employees->where('full_name', 'موظف جديد'))->count());
        $this->assertSame($this->shift('first_night')->getKey(), $edited->fresh()->shift_type_id);
    }

    public function test_the_update_names_button_adds_the_people_who_joined_after_the_roster_was_made(): void
    {
        $rosters = $this->allRosters();
        $this->member($rosters[4]->group, 'موظف جديد');

        $this->rosterPage($rosters[0])
            ->assertDontSee('موظف جديد')
            ->callAction('updateNames')
            ->assertSee('موظف جديد');
    }

    public function test_the_list_has_one_row_for_a_period_with_all_its_groups(): void
    {
        $rosters = $this->allRosters();

        Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->assertCountTableRecords(1)
            ->assertCanSeeTableRecords([$rosters[0]])
            ->assertSee('أ، ب، ج، د، هـ');
    }

    public function test_deleting_the_roster_deletes_every_groups_draft(): void
    {
        $rosters = $this->allRosters();

        $this->rosterPage($rosters[0])->callAction('deleteDraft');

        $this->assertSame(0, Roster::query()->count());
    }

    public function test_a_new_version_of_an_approved_roster_is_started_for_every_group(): void
    {
        $rosters = $this->allRosters();
        $page = $this->rosterPage($rosters[0])->callAction('approve', ['reason' => 'اعتماد']);

        $page->callAction('newVersion', ['reason' => 'تعديل']);

        $this->assertSame(5, RosterVersion::query()->where('status', RosterVersion::STATUS_DRAFT)->where('version_no', 2)->count());
    }

    public function test_the_export_has_every_group(): void
    {
        $rosters = $this->allRosters();
        $versions = app(RosterSelection::class)->alongside($rosters[0], $this->start(), $this->start()->addDays(4));

        $rows = (new RosterExport($rosters[0]->latestVersion(), app(RosterGrid::class), $versions))->array();

        $this->assertSame('المجموعة', $rows[0][0]);
        $this->assertSame(['أ', 'ب', 'ج', 'د', 'هـ'], array_column(array_slice($rows, 1), 0));
        $this->assertStringStartsWith('%PDF', app(RosterReportPdf::class)->render($rosters[0]->latestVersion(), $versions));
    }

    public function test_the_overtime_figure_counts_days_not_hours(): void
    {
        CarbonImmutable::setTestNow('2027-01-20 10:00');
        $group = WorkGroup::factory()->create();
        $employee = Employee::factory()->day()->create(['status' => EmployeeStatus::Active]);

        foreach (['2027-01-05', '2027-01-05', '2027-01-12'] as $date) {
            CoverAssignment::query()->create([
                'employee_id' => $employee->getKey(),
                'work_group_id' => $group->getKey(),
                'shift_type_id' => $this->shift('day')->getKey(),
                'work_date' => $date,
                'hours' => 8,
                'reason' => 'تغطية',
                'status' => CoverAssignment::STATUS_APPROVED,
            ]);
        }

        Livewire::actingAs($this->admin)
            ->test(WorkforceOverview::class)
            ->assertSeeInOrder(['أيام العمل الإضافي هذا الشهر', '2'])
            ->assertDontSee('ساعات العمل الإضافي');

        CarbonImmutable::setTestNow();
    }
}
