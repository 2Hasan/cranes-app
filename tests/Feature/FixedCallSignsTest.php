<?php

namespace Tests\Feature;

use App\Filament\Resources\CallSigns\Pages\ManageCallSigns;
use App\Models\CallSign;
use App\Models\CallSignSequence;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\WorkGroup;
use App\Services\CallSigns;
use App\Services\LeaveRequests;
use App\Services\RosterApprover;
use App\Services\RosterEditor;
use App\Services\RosterGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * The fixed call signs are on every shift: the first ones on it share them out, and the other signs are for the fourth
 * person on and those after.
 */
class FixedCallSignsTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    private const FIXED = ['س1', 'ش3', 'ش5'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();

        foreach (['س1', 'ش3', 'ش4', 'ش5', 'س6'] as $index => $code) {
            CallSign::query()->create(['code' => $code, 'sort_order' => $index + 1, 'is_active' => true, 'is_fixed' => in_array($code, self::FIXED, true)]);
        }
    }

    /** A group that starts its cycle on the day shift with these members. */
    private function crew(string $letter, string ...$names): WorkGroup
    {
        $group = WorkGroup::factory()->create(['name' => 'المجموعة '.$letter]);
        $this->follow($group);

        foreach ($names as $name) {
            $this->member($group, $name);
        }

        return $group;
    }

    /** @return array<string, ?string> The sign of everyone on shift on a day, by name. */
    private function signsOn(Roster $roster, int $offset = 0, ?RosterVersion $version = null): array
    {
        return ($version ?? $roster->latestVersion())->entries()->working()
            ->whereDate('work_date', $this->date($offset))
            ->with(['employee', 'callSign'])
            ->get()
            ->mapWithKeys(fn (RosterEntry $entry): array => [$entry->employee->full_name => $entry->callSign?->code])
            ->sortKeys()
            ->all();
    }

    /** @param  array<int|string, ?string>  $signs */
    private function assertFixed(array $signs): void
    {
        $this->assertEqualsCanonicalizing(self::FIXED, array_values($signs));
    }

    /** @return list<Roster> */
    private function rosters(int $days = 5): array
    {
        return app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays($days - 1), $this->admin)['rosters'];
    }

    public function test_three_on_a_shift_always_have_the_fixed_signs_and_take_turns_with_them(): void
    {
        $roster = $this->generate($this->crew('أ', 'سالم', 'خالد', 'فهد'));

        foreach ([0, 1, 2] as $offset) {
            $this->assertFixed($this->signsOn($roster, $offset));
        }

        $this->assertFixed(array_map(fn (int $offset): string => $this->signsOn($roster, $offset)['سالم'], [0, 1, 2]));
    }

    public function test_the_fourth_on_a_shift_has_another_sign_and_it_is_not_always_the_same_person(): void
    {
        $roster = $this->generate($this->crew('أ', 'سالم', 'خالد', 'فهد', 'ناصر'));
        $fourths = [];

        foreach ([0, 1, 2] as $offset) {
            $signs = $this->signsOn($roster, $offset);
            $others = array_diff($signs, self::FIXED);

            $this->assertFixed(array_intersect($signs, self::FIXED));
            $this->assertCount(1, $others);
            $fourths[] = array_key_first($others);
        }

        $this->assertCount(3, array_unique($fourths));
    }

    public function test_the_one_added_to_a_group_on_its_shift_has_the_other_sign(): void
    {
        $this->crew('B', 'أحمد');
        $this->crew('أ', 'سالم', 'خالد', 'فهد');

        $signs = collect($this->rosters())->flatMap(fn (Roster $roster): array => $this->signsOn($roster))->all();

        $this->assertNotContains($signs['أحمد'], self::FIXED);
        $this->assertFixed(array_diff_key($signs, ['أحمد' => null]));
    }

    public function test_spreading_the_signs_again_gives_the_fixed_ones_to_the_larger_group(): void
    {
        $this->crew('B', 'أحمد');
        $this->crew('أ', 'سالم', 'خالد', 'فهد');
        $rosters = collect($this->rosters());
        RosterEntry::query()->working()->update(['call_sign_id' => CallSign::query()->where('code', 'س1')->value('id')]);

        app(CallSigns::class)->replan($rosters->map->latestVersion()->sortBy('id'));

        $signs = $rosters->flatMap(fn (Roster $roster): array => $this->signsOn($roster))->all();
        $this->assertNotContains($signs['أحمد'], self::FIXED);
        $this->assertFixed(array_diff_key($signs, ['أحمد' => null]));
    }

    public function test_a_fixed_sign_is_used_when_the_groups_sequence_does_not_have_it(): void
    {
        $group = $this->crew('أ', 'سالم', 'خالد', 'فهد');
        $sequence = CallSignSequence::query()->create(['work_group_id' => $group->getKey()]);

        foreach (['ش4', 'س1', 'س6'] as $position => $code) {
            $sequence->items()->create(['call_sign_id' => CallSign::query()->where('code', $code)->value('id'), 'position' => $position + 1]);
        }

        $this->assertFixed($this->signsOn($this->generate($group)));
    }

    public function test_the_fourth_takes_the_fixed_sign_of_someone_who_goes_on_leave_and_gives_it_back(): void
    {
        $roster = $this->generate($this->crew('أ', 'سالم', 'خالد', 'فهد', 'ناصر'));
        $approved = $roster->latestVersion();
        app(RosterApprover::class)->approve($approved, $this->admin, 'اعتماد');
        $before = $this->signsOn($roster);

        $leave = $this->approveLeave($this->employee('سالم'), 'annual', 0, 0);

        $this->assertFixed($this->signsOn($roster));
        $this->assertSame($this->signsOn($roster, 1, $approved), $this->signsOn($roster, 1));

        app(LeaveRequests::class)->cancel($leave, $this->admin, 'رجع');

        $after = $this->signsOn($roster);
        $this->assertSame($before['سالم'], $after['سالم']);
        $this->assertFixed(array_intersect($after, self::FIXED));
        $this->assertCount(4, array_unique($after));
    }

    public function test_someone_moved_off_a_shift_leaves_its_fixed_sign_to_the_fourth(): void
    {
        $roster = $this->generate($this->crew('أ', 'سالم', 'خالد', 'فهد', 'ناصر'));

        app(RosterEditor::class)->setShift($this->entry($roster, 'خالد'), null, 'راحة');

        $signs = $this->signsOn($roster);
        $this->assertCount(3, $signs);
        $this->assertFixed($signs);
    }

    public function test_a_shift_that_already_started_keeps_its_signs(): void
    {
        $roster = $this->generate($this->crew('أ', 'سالم', 'خالد', 'فهد', 'ناصر'));
        $before = $this->signsOn($roster);
        $this->travelTo($this->start()->addHours(12));

        app(RosterEditor::class)->setShift($this->entry($roster, 'خالد'), null, 'راحة');

        unset($before['خالد']);
        $this->assertSame($before, $this->signsOn($roster));
    }

    public function test_the_fixed_signs_are_chosen_on_the_call_signs_page(): void
    {
        $sign = CallSign::query()->where('code', 'ش4')->firstOrFail();

        Livewire::actingAs($this->admin)
            ->test(ManageCallSigns::class)
            ->assertTableColumnFormattedStateSet('is_fixed', 'ثابت في كل نوبة', CallSign::query()->where('code', 'س1')->firstOrFail())
            ->assertTableColumnFormattedStateSet('is_fixed', 'إضافي', $sign)
            ->callTableAction('edit', $sign, data: ['code' => 'ش4', 'sort_order' => 3, 'is_active' => true, 'is_fixed' => true])
            ->assertHasNoTableActionErrors();

        $this->assertTrue($sign->fresh()->is_fixed);
    }

    public function test_the_update_fixes_the_signs_the_owner_named(): void
    {
        $update = require database_path('migrations/2026_12_27_100100_add_is_fixed_to_call_signs.php');
        $fixedAfter = function () use ($update): array {
            $update->down();
            $update->up();

            return CallSign::query()->where('is_fixed', true)->orderBy('sort_order')->pluck('code')->all();
        };

        $this->assertSame(self::FIXED, $fixedAfter());

        // The schedule prints «س 5» where the request says «ش5», so that one is taken when there is no «ش5».
        CallSign::query()->where('code', 'ش5')->update(['code' => 'س 5']);
        CallSign::query()->where('code', 'ش3')->update(['code' => 'ش٣']);

        $this->assertSame(['س1', 'ش٣', 'س 5'], $fixedAfter());
    }
}
