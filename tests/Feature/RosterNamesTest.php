<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeGroupAssignment;
use App\Models\GroupPattern;
use App\Models\Roster;
use App\Models\WorkGroup;
use App\Services\GroupMembership;
use App\Services\GroupRotation;
use App\Services\RosterApprover;
use App\Services\RosterGenerator;
use App\Services\WorkTypeMover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * Who is on a new roster and on which shift: nobody is left out without being named, and the arrangement chosen for a
 * period holds from its first day.
 */
class RosterNamesTest extends TestCase
{
    use BuildsRosters, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    /** @return list<string> The names of those who join after the period begins. */
    private function lateNames(): array
    {
        return app(GroupMembership::class)->lateJoiners($this->start())
            ->map(fn (EmployeeGroupAssignment $placement): string => $placement->employee->full_name)
            ->all();
    }

    /**
     * @param  list<WorkGroup>  $groups
     * @param  list<int>  $places  One for each group, in the same order.
     */
    private function arrange(array $groups, array $places, int $from = 0, int $to = 4): void
    {
        app(GroupRotation::class)->arrange(
            $this->cycle()->versions()->firstOrFail()->getKey(),
            array_combine(array_map(fn (WorkGroup $group): int => $group->getKey(), $groups), $places),
            $this->start()->addDays($from),
            $this->start()->addDays($to),
            $this->admin,
        );
    }

    /** @return array<string, int> Each group's place on a day, by its name. */
    private function placesOn(int $offset): array
    {
        $places = app(GroupRotation::class)->places($this->cycle()->versions()->firstOrFail()->getKey(), $this->start()->addDays($offset));

        return WorkGroup::query()->orderBy('name')->get()
            ->mapWithKeys(fn (WorkGroup $group): array => [$group->name => $places[$group->getKey()]])
            ->all();
    }

    public function test_a_groups_first_pattern_fills_the_days_before_it_even_when_it_is_still_to_come(): void
    {
        $group = WorkGroup::factory()->create();
        $this->follow($group, startsOn: $this->start()->addDays(3));
        $this->member($group, 'موظف أ');

        $roster = $this->generate($group);

        $this->assertSame([], app(RosterGenerator::class)->blankDays($roster));
        $this->assertSame('نهار', $this->entry($roster, 'موظف أ')->shiftType->name);
    }

    public function test_someone_whose_first_placement_begins_after_the_period_does_is_named(): void
    {
        $group = $this->group('أ');
        $this->member($group, 'موظف جديد', $this->start()->addDays(2));

        $this->assertSame(['موظف جديد'], $this->lateNames());
    }

    public function test_someone_hired_during_the_period_is_not_late(): void
    {
        $group = $this->group('أ');
        $employee = $this->member($group, 'موظف جديد', $this->start()->addDays(2));
        $employee->update(['start_date' => $this->date(2)]);

        $this->assertSame([], $this->lateNames());
    }

    public function test_someone_who_leaves_the_day_staff_during_the_period_is_not_late(): void
    {
        $group = $this->group('أ');
        $employee = Employee::factory()->day()->create(['start_date' => null]);
        $employee->daySchedule()->create(['starts_at' => '07:00', 'ends_at' => '15:00', 'working_weekdays' => [0, 1, 2, 3, 4]]);
        app(WorkTypeMover::class)->toShift($employee, $this->start()->addDays(2), $group, 'نقل', $this->admin);

        $this->assertSame([], $this->lateNames());
    }

    public function test_late_joiners_are_brought_forward_to_the_first_day_and_their_names_added(): void
    {
        $group = $this->group('أ');
        $employee = $this->member($group, 'موظف جديد', $this->start()->addDays(2));
        $roster = $this->generate($group);
        $this->assertNull($this->findEntry($roster, 'موظف جديد'));

        app(GroupMembership::class)->bringForward($this->start());
        app(RosterGenerator::class)->addMissing($roster->latestVersion());

        $this->assertSame('نهار', $this->entry($roster, 'موظف جديد')->shiftType->name);
        $this->assertSame([], $this->lateNames());
        $this->assertDatabaseHas('audit_logs', ['action' => 'group.bring_forward', 'subject_id' => $employee->getKey()]);
    }

    public function test_an_arrangement_counts_from_the_first_day_of_a_period_already_begun(): void
    {
        $groups = $this->fiveGroups();
        $this->travelTo($this->date(3).' 10:00');

        $this->arrange($groups, [5, 4, 3, 2, 1]);

        $rosters = app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin)['rosters'];
        $this->assertSame('إجازة شفت', $this->entry($rosters[0], 'موظف أ')->off_label);
        $this->assertSame('نهار', $this->entry($rosters[4], 'موظف هـ')->shiftType->name);
    }

    public function test_the_places_offered_are_those_of_the_first_day_even_when_it_has_passed(): void
    {
        $groups = $this->fiveGroups();
        $this->travelTo($this->date(3).' 10:00');
        $this->follow($groups[0], daysLater: 3, startsOn: $this->start()->addDays(3));

        $this->assertSame(1, $this->placesOn(0)['المجموعة أ']);
    }

    public function test_an_arrangement_leaves_the_approved_days_of_the_period_on_the_old_one(): void
    {
        $groups = $this->fiveGroups();

        foreach ($groups as $group) {
            app(RosterApprover::class)->approve($this->generate($group, 2)->latestVersion(), $this->admin, 'اعتماد');
        }

        $this->arrange($groups, [5, 4, 3, 2, 1]);

        // The third day is the first without an approved roster; the new places are still those of the first day.
        $this->assertSame(1, $this->placesOn(0)['المجموعة أ']);
        $this->assertSame(2, $this->placesOn(2)['المجموعة أ']);
        $this->assertSame(
            [$this->date(), $this->date(2)],
            GroupPattern::query()->where('work_group_id', $groups[0]->getKey())->orderBy('starts_on')->get()
                ->map(fn (GroupPattern $pattern): string => $pattern->starts_on->toDateString())->all(),
        );
    }

    public function test_an_arrangement_does_not_change_the_roster_that_follows_the_period(): void
    {
        $groups = $this->fiveGroups();
        app(RosterGenerator::class)->generateAll($this->start()->addDays(5), $this->start()->addDays(9), $this->admin);
        $before = $this->placesOn(5);

        $this->arrange($groups, [5, 4, 3, 2, 1]);

        $this->assertSame(5, $this->placesOn(0)['المجموعة أ']);
        $this->assertSame($before, $this->placesOn(5));
    }

    public function test_days_that_already_have_a_roster_are_left_out_of_a_new_one(): void
    {
        $this->publishedRosters(2);

        $result = app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin);

        $this->assertSame(5, $result['created']);
        $this->assertSame([], $result['skipped']);
        $this->assertSame(
            [$this->date(2), $this->date(4)],
            [$result['rosters'][0]->period_start->toDateString(), $result['rosters'][0]->period_end->toDateString()],
        );
    }

    public function test_drafts_inside_the_period_are_made_again_with_it_when_asked(): void
    {
        $this->draftRosters(2);

        $result = app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin, replaceDrafts: true);

        $this->assertSame(5, Roster::query()->count());
        $this->assertSame($this->date(), $result['rosters'][0]->period_start->toDateString());
    }

    public function test_a_group_without_a_pattern_takes_the_next_free_place_and_the_others_stay(): void
    {
        $this->group('أ', daysLater: 1);
        $this->member(WorkGroup::factory()->create(['name' => 'المجموعة ب']), 'موظف ب');

        app(GroupRotation::class)->placeNew($this->start(), $this->start()->addDays(4), $this->admin);

        $this->assertSame(['المجموعة أ' => 5, 'المجموعة ب' => 1], $this->placesOn(0));
        $this->assertSame(2, GroupPattern::query()->count());
    }

    public function test_a_period_whose_days_all_have_rosters_makes_none(): void
    {
        $this->draftRosters();

        $result = app(RosterGenerator::class)->generateAll($this->start()->addDay(), $this->start()->addDays(2), $this->admin);

        $this->assertSame(0, $result['created']);
        $this->assertCount(5, $result['skipped']);
        $this->assertSame(5, Roster::query()->count());
    }

    public function test_a_period_made_twice_uses_the_newest_of_the_two(): void
    {
        $group = $this->group('أ');
        $older = $this->generate($group);
        $newer = $this->generate($group);
        $this->member($group, 'موظف جديد');

        app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin);

        $this->assertTrue($older->inUse()->is($newer));
        $this->assertNotNull($this->findEntry($newer, 'موظف جديد'));
        $this->assertNull($this->findEntry($older, 'موظف جديد'));
    }

    public function test_an_approved_roster_is_in_use_before_a_newer_draft_of_the_same_period(): void
    {
        $group = $this->group('أ');
        $older = $this->generate($group);
        $newer = $this->generate($group);
        app(RosterApprover::class)->approve($older->latestVersion(), $this->admin);

        $this->assertTrue($newer->inUse()->is($older));
    }
}
