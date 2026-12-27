<?php

namespace Tests\Feature;

use App\Filament\Resources\Patterns\Pages\ManagePatterns;
use App\Models\Pattern;
use App\Models\PatternStep;
use App\Models\PatternVersion;
use App\Models\RosterEntry;
use App\Services\PatternAssignments;
use App\Services\RosterVersioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/** The first day off after the shifts is «راحة», and the days off that follow it are «إجازة شفت». */
class CycleDayOffNamesTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    /**
     * Saves a cycle: a shift's code for a day of work, null for a day off with no name, anything else for its name.
     *
     * @param  list<?string>  $days
     */
    private function pattern(array $days): PatternVersion
    {
        $codes = ['day', 'first_night', 'last_night'];

        return app(PatternAssignments::class)->savePattern(null, 'نمط '.uniqid(), array_map(fn (?string $day): array => in_array($day, $codes, true)
            ? ['shift_type_id' => $this->shift($day)->getKey(), 'off_label' => null]
            : ['shift_type_id' => null, 'off_label' => $day], $days))->versions()->firstOrFail();
    }

    /** @return list<?string> */
    private function names(PatternVersion $version): array
    {
        return $version->steps()->get()->map(fn (PatternStep $step): ?string => $step->off_label)->all();
    }

    private function update(): void
    {
        (require database_path('migrations/2026_12_27_100000_name_the_days_off_of_each_cycle.php'))->up();
    }

    public function test_days_off_with_no_name_are_named_by_their_order(): void
    {
        $this->assertSame([null, null, null, 'راحة', 'إجازة شفت'], $this->names($this->pattern(['day', 'first_night', 'last_night', null, null])));
        $this->assertSame([null, 'راحة', null, 'راحة'], $this->names($this->pattern(['day', null, 'last_night', null])));
    }

    public function test_a_cycle_that_begins_on_a_day_off_continues_the_ones_at_its_end(): void
    {
        $this->assertSame(['إجازة شفت', null, 'راحة'], $this->names($this->pattern([null, 'day', null])));
    }

    public function test_a_name_given_to_a_day_off_is_kept(): void
    {
        $this->assertSame([null, 'تدريب', 'إجازة شفت'], $this->names($this->pattern(['day', 'تدريب', null])));
    }

    public function test_the_two_names_are_choices_beside_the_shifts(): void
    {
        Livewire::actingAs($this->admin)
            ->test(ManagePatterns::class)
            ->callAction('create', data: ['name' => 'ثلاثة ويومان', 'is_active' => true, 'steps' => [
                ['kind' => 'shift:'.$this->shift('day')->getKey()],
                ['kind' => 'off:راحة'],
                ['kind' => 'off:إجازة شفت'],
                ['kind' => 'off', 'off_label' => 'تدريب'],
            ]])
            ->assertHasNoFormErrors();

        $pattern = Pattern::query()->where('name', 'ثلاثة ويومان')->firstOrFail();
        $this->assertSame([null, 'راحة', 'إجازة شفت', 'تدريب'], $this->names($pattern->versions()->firstOrFail()));

        $edit = Livewire::actingAs($this->admin)->test(ManagePatterns::class)->mountTableAction('edit', $pattern);

        $this->assertSame(
            [['shift:'.$this->shift('day')->getKey(), null], ['off:راحة', null], ['off:إجازة شفت', null], ['off', 'تدريب']],
            collect($edit->get('mountedActions.0.data.steps'))->map(fn (array $step): array => [$step['kind'], $step['off_label'] ?? null])->values()->all(),
        );
    }

    public function test_the_update_names_the_second_day_off_of_saved_cycles(): void
    {
        $both = $this->pattern(['day', 'last_night', 'راحة', 'راحة']);
        $old = $this->pattern(['day', 'راحة', 'إجازة']);
        $single = $this->pattern(['day', 'إجازة', 'last_night', 'راحة']);
        $named = $this->pattern(['day', 'راحة', 'تدريب']);

        $this->update();

        $this->assertSame([null, null, 'راحة', 'إجازة شفت'], $this->names($both));
        $this->assertSame([null, 'راحة', 'إجازة شفت'], $this->names($old));
        $this->assertSame([null, 'إجازة شفت', null, 'راحة'], $this->names($single));
        $this->assertSame([null, 'راحة', 'تدريب'], $this->names($named));
    }

    public function test_the_update_names_the_days_of_the_rosters_already_made(): void
    {
        $rosters = $this->publishedRosters();
        RosterEntry::query()->where('status', RosterEntry::STATUS_OFF)->update(['off_label' => 'راحة']);
        PatternStep::query()->whereNotNull('off_label')->update(['off_label' => 'راحة']);
        $draft = app(RosterVersioner::class)->newDraft($rosters[0], $this->admin, 'تعديل');

        $this->update();

        // أ rests on day 3 and is off on day 4; ب, a day behind, is off on day 0, the first of the roster.
        $this->assertSame('راحة', $this->entry($rosters[0], 'موظف أ', 3)->off_label);
        $this->assertSame('إجازة شفت', $this->entry($rosters[0], 'موظف أ', 4)->off_label);
        $this->assertSame('إجازة شفت', $this->entry($rosters[1], 'موظف ب', 0)->off_label);
        $this->assertSame([], app(RosterVersioner::class)->diff($rosters[0]->publishedVersion(), $draft));
    }

    public function test_the_update_keeps_the_place_someone_was_moved_to(): void
    {
        $roster = $this->draftRosters()[0];
        $this->entry($roster, 'موظف أ', 4)->update(['off_label' => 'راحة', 'source' => RosterEntry::SOURCE_MANUAL]);

        $this->update();

        $this->assertSame('راحة', $this->entry($roster, 'موظف أ', 4)->off_label);
    }
}
