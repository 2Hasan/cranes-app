<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Filament\Resources\Rosters\Pages\ManageRosters;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Filament\Widgets\WorkforceOverview;
use App\Models\CallSign;
use App\Models\CoverAssignment;
use App\Models\Employee;
use App\Models\EmployeeCallSignPin;
use App\Models\Pattern;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\GroupMembership;
use App\Services\PatternAssignments;
use App\Services\RosterChecker;
use App\Services\RosterEditor;
use App\Services\RosterGenerator;
use App\Services\RosterGrid;
use App\Services\RosterSelection;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->assertSame([], $day['rest']);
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
        $this->assertSame([['label' => 'راحة', 'groups' => 'ج'], ['label' => 'إجازة', 'groups' => 'ب']], $days[0]['rest']);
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

    public function test_the_roster_page_shows_every_group_and_can_narrow_to_its_own(): void
    {
        $rosters = $this->allRosters();

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $rosters[0]->getKey()])
            ->assertSee('موظف أ')
            ->assertSee('موظف هـ')
            ->set('allGroups', false)
            ->assertSee('موظف أ')
            ->assertDontSee('موظف هـ')
            ->set('allGroups', true)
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
            ->callAction('approveAll', ['reason' => 'اعتماد الدورة'])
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
