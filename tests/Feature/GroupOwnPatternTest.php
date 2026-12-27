<?php

namespace Tests\Feature;

use App\Filament\Resources\Rosters\Pages\ManageRosters;
use App\Filament\Resources\WorkGroups\Pages\ManageWorkGroups;
use App\Models\GroupPattern;
use App\Models\Pattern;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\WorkGroup;
use App\Services\GroupRotation;
use App\Services\PatternAssignments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/** Each group can follow a cycle of its own: the groups page names it, and a new roster keeps it. */
class GroupOwnPatternTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    /** A cycle of the day shift every other day. */
    private function dayAndRest(): Pattern
    {
        return app(PatternAssignments::class)->savePattern(null, 'يوم ويوم', [
            ['shift_type_id' => $this->shift('day')->getKey(), 'off_label' => null],
            ['shift_type_id' => null, 'off_label' => null],
        ]);
    }

    private function groupOn(string $letter, ?Pattern $pattern): WorkGroup
    {
        $group = WorkGroup::factory()->create(['name' => 'المجموعة '.$letter]);
        $this->member($group, 'موظف '.$letter);

        if ($pattern !== null) {
            app(PatternAssignments::class)->assignGroup($group, $pattern->versions()->firstOrFail(), $this->start(), $this->start(), $this->admin);
        }

        return $group;
    }

    /** @param  array<string, mixed>  $data */
    private function create(array $data = []): Testable
    {
        return Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->callAction('generate', ['period_start' => $this->date(), 'period_end' => $this->date(4), ...$data])
            ->assertHasNoActionErrors();
    }

    /** @return list<string> What a group's only member does on each day of the newest roster. */
    private function days(WorkGroup $group): array
    {
        return Roster::query()->where('work_group_id', $group->getKey())->latest('id')->firstOrFail()->latestVersion()
            ->entries()->with('shiftType')->orderBy('work_date')->get()
            ->map(fn (RosterEntry $entry): string => $entry->stateLabel())
            ->all();
    }

    public function test_a_new_roster_keeps_each_group_on_its_own_cycle(): void
    {
        $five = $this->groupOn('أ', $this->cycle());
        $two = $this->groupOn('B', $this->dayAndRest());
        $before = GroupPattern::query()->orderBy('id')->get()->toArray();

        $this->create();

        $this->assertSame(['نهار', 'أول ليل', 'آخر ليل', 'راحة', 'إجازة شفت'], $this->days($five));
        $this->assertSame(['نهار', 'راحة', 'نهار', 'راحة', 'نهار'], $this->days($two));
        $this->assertSame($before, GroupPattern::query()->orderBy('id')->get()->toArray());
    }

    public function test_one_cycle_can_still_be_chosen_for_all(): void
    {
        $five = $this->groupOn('أ', $this->cycle());
        $two = $this->groupOn('B', $this->dayAndRest());

        $this->create([
            'arrangement' => 'one',
            'cycle' => $this->cycle()->versions()->firstOrFail()->getKey(),
            'places' => [$five->getKey() => 1, $two->getKey() => 2],
        ]);

        $this->assertSame(['أول ليل', 'آخر ليل', 'راحة', 'إجازة شفت', 'نهار'], $this->days($two));
    }

    public function test_the_window_shows_the_cycle_of_each_group_and_its_first_day(): void
    {
        $this->groupOn('أ', $this->cycle());
        $this->groupOn('B', $this->dayAndRest());
        $this->groupOn('ج', null);

        Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->mountAction('generate')
            ->assertSchemaStateSet(['arrangement' => 'own'])
            ->assertMountedActionModalSee(['نمط كل مجموعة', 'دورة المجموعة', 'يوم ويوم', 'بلا نمط'])
            ->assertMountedActionModalDontSee('هذه نوبة كل مجموعة في أول يوم');

        $this->assertSame(
            [['B', 'يوم ويوم', 'راحة'], ['أ', 'دورة المجموعة', 'أول ليل'], ['ج', null, null]],
            array_map(fn (array $row): array => [$row['group'], $row['cycle'], $row['first']], app(GroupRotation::class)->own($this->start()->addDay())),
        );
    }

    public function test_without_any_cycle_on_the_groups_the_window_asks_for_one(): void
    {
        $this->groupOn('أ', null);

        Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->mountAction('generate')
            ->assertSchemaStateSet(['arrangement' => 'one'])
            ->assertMountedActionModalDontSee('نمط كل مجموعة');
    }

    public function test_a_group_with_no_cycle_joins_the_one_the_others_follow(): void
    {
        $this->groupOn('أ', $this->cycle());
        $new = $this->groupOn('ج', null);

        $this->create()->assertNotified();

        $this->assertSame(['أول ليل', 'آخر ليل', 'راحة', 'إجازة شفت', 'نهار'], $this->days($new));
    }

    public function test_a_cycle_edited_since_is_followed_as_it_is_now(): void
    {
        $group = $this->groupOn('B', $this->dayAndRest());
        $pattern = Pattern::query()->where('name', 'يوم ويوم')->firstOrFail();
        app(PatternAssignments::class)->savePattern($pattern, 'يوم ويوم', [
            ['shift_type_id' => $this->shift('last_night')->getKey(), 'off_label' => null],
            ['shift_type_id' => null, 'off_label' => 'تدريب'],
        ]);

        $this->create(['period_start' => $this->date(1), 'period_end' => $this->date(4)]);

        $this->assertSame(['تدريب', 'آخر ليل', 'تدريب', 'آخر ليل'], $this->days($group));
        $this->assertSame(['نهار', 'راحة'], $group->patterns()->orderBy('starts_on')->firstOrFail()->version->dayNames());
    }

    public function test_a_change_of_cycle_during_the_period_is_kept(): void
    {
        $group = $this->groupOn('B', $this->dayAndRest());
        app(PatternAssignments::class)->assignGroup($group, $this->cycle()->versions()->firstOrFail(), $this->start()->addDays(2), $this->start()->addDays(2), $this->admin);

        $this->create();

        $this->assertSame(['نهار', 'راحة', 'نهار', 'أول ليل', 'آخر ليل'], $this->days($group));
    }

    public function test_an_edited_cycle_keeps_the_places_of_its_groups_when_chosen_for_all(): void
    {
        $this->fiveGroups();
        $before = app(GroupRotation::class)->places($this->cycle()->versions()->firstOrFail()->getKey(), $this->start());

        $edited = app(PatternAssignments::class)->savePattern($this->cycle(), 'دورة المجموعة', [
            ['shift_type_id' => $this->shift('day')->getKey(), 'off_label' => null],
            ['shift_type_id' => $this->shift('first_night')->getKey(), 'off_label' => null],
            ['shift_type_id' => $this->shift('last_night')->getKey(), 'off_label' => null],
            ['shift_type_id' => null, 'off_label' => 'راحة'],
            ['shift_type_id' => null, 'off_label' => 'تدريب'],
        ])->versions()->orderByDesc('version_no')->firstOrFail();

        $rotation = app(GroupRotation::class);
        $this->assertSame($edited->getKey(), $rotation->defaultCycle());
        $this->assertSame($before, $rotation->places($edited->getKey(), $this->start()));
    }

    public function test_the_groups_page_names_the_cycle_of_each_group(): void
    {
        $this->travelTo($this->start()->addDay());
        $five = $this->groupOn('أ', null);
        $this->follow($five, 0, $this->start()->addDay());
        $none = $this->groupOn('ج', null);

        Livewire::actingAs($this->admin)
            ->test(ManageWorkGroups::class)
            ->assertTableColumnStateSet('pattern', 'دورة المجموعة', $five)
            ->assertTableColumnHasDescription('pattern', 'نهار ← أول ليل ← آخر ليل ← راحة ← إجازة شفت', $five)
            ->assertTableColumnStateSet('pattern', null, $none)
            ->assertSee('بلا نمط');
    }

    public function test_the_groups_page_says_when_another_cycle_starts_and_when_a_newer_one_waits(): void
    {
        $group = $this->groupOn('B', $this->dayAndRest());
        $this->travelTo($this->start()->addDay());
        app(PatternAssignments::class)->assignGroup($group, $this->cycle()->versions()->firstOrFail(), $this->start()->addDays(3), $this->start()->addDays(3), $this->admin);
        app(PatternAssignments::class)->savePattern(Pattern::query()->where('name', 'يوم ويوم')->firstOrFail(), 'يوم ويوم', [
            ['shift_type_id' => $this->shift('last_night')->getKey(), 'off_label' => null],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ManageWorkGroups::class)
            ->assertTableColumnStateSet('pattern', 'يوم ويوم', $group)
            ->assertSee('نهار ← راحة')
            ->assertSee('من 8/1/2027: دورة المجموعة')
            ->assertSee('عُدّل هذا النمط بعد تعيينه');
    }

    public function test_the_cycle_window_of_a_group_opens_on_the_cycle_it_follows(): void
    {
        $group = $this->groupOn('B', $this->dayAndRest());
        $this->travelTo($this->start()->addDay());

        Livewire::actingAs($this->admin)
            ->test(ManageWorkGroups::class)
            ->mountTableAction('pattern', $group)
            ->assertSchemaStateSet([
                'pattern_version_id' => $group->patterns()->firstOrFail()->pattern_version_id,
                'anchor_date' => $this->date(),
                'starts_on' => $this->date(1),
            ]);
    }
}
