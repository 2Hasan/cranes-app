<?php

namespace Tests\Feature;

use App\Filament\Resources\Employees\Pages\ManageEmployees;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Models\CallSign;
use App\Models\CallSignSequence;
use App\Models\Employee;
use App\Models\EmployeeCallSignPin;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\WorkGroup;
use App\Services\CallSigns;
use App\Services\LeaveRequests;
use App\Services\RosterApprover;
use App\Services\RosterGenerator;
use App\Services\RosterVersioner;
use App\Services\WorkforceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * Nobody on a shift has the call sign of someone else on it: a pinned sign is its owner's alone, and the others share
 * out the rest.
 */
class CallSignPerShiftTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    private function signs(string ...$codes): void
    {
        foreach ($codes as $code) {
            CallSign::query()->create(['code' => $code, 'sort_order' => CallSign::query()->count() + 1, 'is_active' => true]);
        }
    }

    private function sign(string $code): CallSign
    {
        return CallSign::query()->where('code', $code)->firstOrFail();
    }

    private function pin(string $name, string $code): void
    {
        EmployeeCallSignPin::query()->create([
            'employee_id' => $this->employee($name)->getKey(),
            'call_sign_id' => $this->sign($code)->getKey(),
            'enabled' => true,
        ]);
    }

    /** A group on day, first night and last night with these members. */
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
    private function signsOn(Roster $roster, int $offset = 0): array
    {
        return $roster->latestVersion()->entries()
            ->whereDate('work_date', $this->date($offset))
            ->working()
            ->with(['employee', 'callSign'])
            ->get()
            ->mapWithKeys(fn (RosterEntry $entry): array => [$entry->employee->full_name => $entry->callSign?->code])
            ->all();
    }

    /** Gives entries signs directly, as an earlier version of the app left them. */
    private function giveSigns(Roster $roster, int $offset, array $signs): void
    {
        foreach ($signs as $name => $code) {
            $this->entry($roster, $name, $offset)->update(['call_sign_id' => $code === null ? null : $this->sign($code)->getKey()]);
        }
    }

    private function page(Roster $roster): Testable
    {
        return Livewire::actingAs($this->admin)->test(ViewRoster::class, ['record' => $roster->getKey()]);
    }

    public function test_a_pinned_sign_is_given_to_nobody_else_on_the_shift(): void
    {
        $this->signs('س1', 'ش3', 'س5');
        $group = $this->crew('أ', 'سيف', 'صادق', 'محمد');
        $this->pin('محمد', 'س1');

        $roster = $this->generate($group, 3);

        foreach ([0, 1, 2] as $offset) {
            $signs = $this->signsOn($roster, $offset);

            $this->assertSame('س1', $signs['محمد']);
            $this->assertEqualsCanonicalizing(['س1', 'ش3', 'س5'], array_values($signs));
        }
    }

    public function test_the_others_keep_rotating_through_the_signs_that_are_not_pinned(): void
    {
        $this->signs('س1', 'ش3', 'س5');
        $group = $this->crew('أ', 'سيف', 'صادق', 'محمد');
        $this->pin('محمد', 'س1');

        $roster = $this->generate($group, 3);

        $this->assertSame(['ش3', 'س5', 'ش3'], array_map(fn (int $offset): ?string => $this->signsOn($roster, $offset)['سيف'], [0, 1, 2]));
    }

    public function test_when_two_on_a_shift_are_pinned_to_one_sign_only_the_first_pinned_has_it(): void
    {
        $this->signs('س1', 'ش3');
        $group = $this->crew('أ', 'سيف', 'صادق');
        $this->pin('صادق', 'س1');
        $this->pin('سيف', 'س1');

        $this->assertSame(['سيف' => 'ش3', 'صادق' => 'س1'], $this->signsOn($this->generate($group, 1)));
    }

    public function test_signs_outside_the_groups_sequence_are_used_when_it_is_shorter_than_the_shift(): void
    {
        $this->signs('س1', 'ش3', 'ش4');
        $group = $this->crew('أ', 'سيف', 'صادق', 'محمد');
        $sequence = CallSignSequence::query()->create(['work_group_id' => $group->getKey()]);
        $sequence->items()->create(['call_sign_id' => $this->sign('ش3')->getKey(), 'position' => 1]);

        $this->assertSame(['سيف' => 'ش3', 'صادق' => 'س1', 'محمد' => 'ش4'], $this->signsOn($this->generate($group, 1)));
    }

    public function test_someone_is_left_without_a_sign_when_there_are_fewer_signs_than_people(): void
    {
        $this->signs('س1', 'ش3');
        $group = $this->crew('أ', 'سيف', 'صادق', 'محمد');

        $this->assertSame(['سيف' => 'س1', 'صادق' => 'ش3', 'محمد' => null], $this->signsOn($this->generate($group, 1)));
    }

    public function test_a_sign_is_repeated_when_the_duplicate_rule_is_off(): void
    {
        app(WorkforceSettings::class)->save(['call_sign_duplicate_rule' => false]);
        $this->signs('س1');
        $group = $this->crew('أ', 'سيف', 'صادق');

        $this->assertSame(['سيف' => 'س1', 'صادق' => 'س1'], $this->signsOn($this->generate($group, 1)));
    }

    public function test_two_groups_on_the_same_shift_share_no_sign(): void
    {
        $this->signs('س1', 'ش3');
        $this->crew('أ', 'سيف');
        $this->crew('ب', 'فارس');

        [$first, $second] = app(RosterGenerator::class)->generateAll($this->start(), $this->start(), $this->admin)['rosters'];

        $this->assertSame(['سيف' => 'س1'], $this->signsOn($first));
        $this->assertSame(['فارس' => 'ش3'], $this->signsOn($second));
    }

    public function test_a_sign_pinned_in_one_group_is_taken_back_from_another_group_on_the_shift(): void
    {
        $this->signs('س1', 'ش3');
        $this->crew('أ', 'سيف');
        $this->crew('ب', 'فارس');
        $this->pin('فارس', 'س1');

        [$first, $second] = app(RosterGenerator::class)->generateAll($this->start(), $this->start(), $this->admin)['rosters'];

        $this->assertSame(['سيف' => 'ش3'], $this->signsOn($first));
        $this->assertSame(['فارس' => 'س1'], $this->signsOn($second));
    }

    public function test_an_approved_roster_does_not_lose_a_sign_to_someone_pinned_in_another_group(): void
    {
        $this->signs('س1', 'ش3');
        $approved = $this->generate($this->crew('أ', 'سيف'), 1);
        app(RosterApprover::class)->approve($approved->latestVersion(), $this->admin);
        $group = $this->crew('ب', 'فارس');
        $this->pin('فارس', 'س1');

        $this->assertSame(['فارس' => 'ش3'], $this->signsOn($this->generate($group, 1)));
        $this->assertSame(['سيف' => 'س1'], $this->signsOn($approved));
    }

    public function test_spreading_the_signs_again_ends_the_repeats_of_a_draft(): void
    {
        $this->signs('س1', 'ش3', 'س5');
        $roster = $this->generate($this->crew('أ', 'سيف', 'صادق', 'محمد'), 1);
        $this->giveSigns($roster, 0, ['سيف' => 'س1', 'صادق' => 'س5', 'محمد' => 'س5']);
        $this->pin('محمد', 'س1');

        $this->page($roster)->callAction('callSigns')->assertHasNoActionErrors();

        $this->assertSame(['سيف' => 'ش3', 'صادق' => 'س5', 'محمد' => 'س1'], $this->signsOn($roster));
    }

    public function test_the_signs_of_an_approved_roster_are_spread_again_as_changes_to_approve(): void
    {
        $this->signs('س1', 'ش3');
        $roster = $this->generate($this->crew('أ', 'سيف', 'صادق'), 1);
        $this->giveSigns($roster, 0, ['سيف' => 'س1', 'صادق' => 'س1']);
        $approved = $roster->latestVersion();
        app(RosterApprover::class)->approve($approved, $this->admin);

        $page = $this->page($roster)->callAction('callSigns')->assertHasNoActionErrors();

        $this->assertSame(['سيف' => 'س1', 'صادق' => 'ش3'], $this->signsOn($roster));
        $this->assertSame(RosterVersion::STATUS_DRAFT, $roster->latestVersion()->status);
        $this->assertSame([$this->sign('س1')->getKey()], $approved->entries()->pluck('call_sign_id')->unique()->all());

        $page->mountAction('approve')->assertMountedActionModalSee('تغيّر النداء في نوبة واحدة');
    }

    public function test_shifts_that_already_started_on_an_approved_roster_keep_their_signs(): void
    {
        $this->signs('س1', 'ش3');
        $roster = $this->generate($this->crew('أ', 'سيف', 'صادق'), 3);
        $repeated = ['سيف' => 'س1', 'صادق' => 'س1'];
        $this->giveSigns($roster, 0, $repeated);
        $this->giveSigns($roster, 2, $repeated);
        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin);
        $this->travelTo($this->start()->addDay());

        $this->page($roster)->callAction('callSigns');

        $this->assertSame($repeated, $this->signsOn($roster));
        $this->assertCount(2, array_unique($this->signsOn($roster, 2)));
    }

    public function test_nothing_waits_for_approval_when_spreading_the_signs_changes_none(): void
    {
        $this->signs('س1', 'ش3');
        $roster = $this->generate($this->crew('أ', 'سيف', 'صادق'), 1);
        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin);

        $this->page($roster)->callAction('callSigns');

        $this->assertTrue($roster->latestVersion()->isApproved());
    }

    public function test_signs_spread_again_stay_when_a_later_swap_is_undone(): void
    {
        $this->signs('س1', 'ش3', 'س5', 'ش4');
        $roster = $this->publishedRosters()[0];
        $this->giveSigns($roster, 0, ['موظف أ' => 'ش4']);
        $page = $this->page($roster)->callAction('callSigns');
        $this->assertSame(['موظف أ' => 'س1'], $this->signsOn($roster));

        $page->call('clickCell', $this->entry($roster, 'موظف أ')->getKey())
            ->call('moveHere', $this->date(), $this->shift('first_night')->getKey())
            ->call('undoLastSwap');

        $this->assertSame(['موظف أ' => 'س1'], $this->signsOn($roster));
    }

    public function test_undoing_a_move_gives_the_sign_back_from_whoever_took_it(): void
    {
        $this->signs('س1');
        $roster = $this->generate($this->crew('أ', 'سيف', 'صادق'), 1);
        $before = ['سيف' => 'س1', 'صادق' => null];
        $this->assertSame($before, $this->signsOn($roster));

        $page = $this->page($roster)
            ->call('clickCell', $this->entry($roster, 'سيف')->getKey())
            ->call('moveHere', $this->date(), $this->shift('first_night')->getKey());
        $this->assertSame('س1', $this->signsOn($roster)['صادق']);

        $page->call('undoLastSwap');

        $this->assertSame($before, $this->signsOn($roster));
    }

    public function test_someone_back_from_a_cancelled_leave_shares_no_sign_with_who_took_theirs(): void
    {
        $this->signs('س1');
        $roster = $this->generate($this->crew('أ', 'سيف', 'صادق'), 1);
        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin);
        $leave = $this->approveLeave($this->employee('سيف'), 'annual', 0, 0);
        $this->assertSame(['صادق' => 'س1'], $this->signsOn($roster));

        app(LeaveRequests::class)->cancel($leave, $this->admin, 'تغيّر الظرف');

        $this->assertSame(['سيف' => 'س1', 'صادق' => null], $this->signsOn($roster));
    }

    public function test_someone_back_from_a_cancelled_leave_keeps_their_sign_while_changes_wait_for_approval(): void
    {
        $this->signs('س1', 'ش3', 'س5');
        $roster = $this->generate($this->crew('أ', 'سيف', 'صادق'), 1);
        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin);
        $leave = $this->approveLeave($this->employee('سيف'), 'annual', 0, 0);
        app(RosterVersioner::class)->newDraft($roster, $this->admin, 'تعديل');

        app(LeaveRequests::class)->cancel($leave, $this->admin, 'تغيّر الظرف');

        $published = $roster->publishedVersion()->entries()->with('callSign')->orderBy('employee_id')->get()->pluck('callSign.code')->all();
        $this->assertSame(['س1', 'ش3'], $published);
        $this->assertSame(['سيف' => 'س1', 'صادق' => 'ش3'], $this->signsOn($roster));
    }

    public function test_someone_pinned_who_is_moved_to_a_shift_takes_their_sign_from_who_has_it_there(): void
    {
        $this->signs('س1', 'ش3');
        $rosters = $this->draftRosters();
        $this->pin('موظف أ', 'س1');
        $this->giveSigns($rosters[0], 0, ['موظف أ' => 'س1']);
        $this->giveSigns($rosters[4], 0, ['موظف هـ' => 'س1']);

        $this->page($rosters[0])
            ->call('clickCell', $this->entry($rosters[0], 'موظف أ')->getKey())
            ->call('moveHere', $this->date(), $this->shift('first_night')->getKey());

        $this->assertSame(['موظف أ' => 'س1'], $this->signsOn($rosters[0]));
        $this->assertSame(['موظف هـ' => 'ش3'], $this->signsOn($rosters[4]));
    }

    public function test_a_sign_used_by_another_group_on_the_shift_is_refused_by_hand(): void
    {
        $this->signs('س1', 'ش3');
        $this->crew('أ', 'سيف');
        $this->crew('ب', 'فارس');
        [$first] = app(RosterGenerator::class)->generateAll($this->start(), $this->start(), $this->admin)['rosters'];

        $this->expectException(ValidationException::class);

        app(CallSigns::class)->setManual($this->entry($first, 'سيف'), $this->sign('ش3'), $this->admin, 'طلب المشرف');
    }

    public function test_one_sign_is_not_pinned_to_two_people_of_a_group(): void
    {
        $this->signs('س1', 'ش3');
        $this->crew('أ', 'سيف', 'صادق');
        $this->crew('ب', 'فارس');
        $pin = fn (string $name): Testable => Livewire::actingAs($this->admin)
            ->test(ManageEmployees::class)
            ->callTableAction('callSignPin', $this->employee($name), ['call_sign_id' => $this->sign('س1')->getKey(), 'enabled' => true]);
        $pinned = fn (string $name): bool => EmployeeCallSignPin::query()->where('employee_id', Employee::query()->where('full_name', $name)->value('id'))->exists();
        $this->travelTo($this->start());

        $pin('سيف');
        $pin('صادق')->assertNotified('لم يُثبَّت النداء');
        $pin('فارس');

        $this->assertTrue($pinned('سيف'));
        $this->assertFalse($pinned('صادق'));
        $this->assertTrue($pinned('فارس'));
    }

    public function test_the_roster_page_names_who_has_no_sign(): void
    {
        $this->signs('س1');
        $roster = $this->generate($this->crew('أ', 'سيف', 'صادق'), 3);

        $this->page($roster)->assertSeeText('بلا نداء: صادق');

        $this->signs('ش3');

        $this->page($roster)->callAction('callSigns')->assertDontSeeText('بلا نداء:');
    }

    public function test_the_roster_page_names_nobody_while_no_signs_are_in_use(): void
    {
        $roster = $this->generate($this->crew('أ', 'سيف'), 3);

        $this->page($roster)->assertDontSeeText('بلا نداء:');
    }
}
