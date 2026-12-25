<?php

namespace Tests\Feature;

use App\Filament\Resources\Rosters\Pages\ManageRosters;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Models\CallSign;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Roster;
use App\Models\RosterVersion;
use App\Models\User;
use App\Models\WorkGroup;
use App\Notifications\WorkforceNotification;
use App\Services\DailySheet;
use App\Services\PatternAssignments;
use App\Services\RosterApprover;
use App\Services\RosterChecker;
use App\Services\RosterGenerator;
use App\Services\RosterSelection;
use App\Services\RosterSuggester;
use App\Services\RosterVersioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * The roster page: one roster of all the groups. On the first day «أ» is on day, «هـ» on first night, «د» on last night,
 * «ج» rests and «ب» is on the cycle's day off.
 */
class RosterPageTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    private function page(Roster $roster, ?User $user = null): Testable
    {
        return Livewire::actingAs($user ?? $this->admin)->test(ViewRoster::class, ['record' => $roster->getKey()]);
    }

    /** @return list<string> The names on a shift of the sheet everyone sees. */
    private function shared(string $shift): array
    {
        return array_column(collect(app(DailySheet::class)->build($this->start())['shifts'])->firstWhere('code', $shift)['people'], 'name');
    }

    private function draftCount(): int
    {
        return RosterVersion::query()->where('status', RosterVersion::STATUS_DRAFT)->count();
    }

    public function test_an_approved_roster_is_changed_only_after_pressing_edit(): void
    {
        $rosters = $this->publishedRosters();

        $this->page($rosters[0])
            ->call('clickCell', $this->entry($rosters[0], 'موظف أ')->getKey())
            ->assertSet('swapFirst', null)
            ->callAction('edit')
            ->call('clickCell', $this->entry($rosters[0], 'موظف أ')->getKey())
            ->assertSet('swapFirst', $this->entry($rosters[0], 'موظف أ')->getKey());

        $this->assertSame(0, $this->draftCount());
    }

    public function test_a_change_to_an_approved_roster_waits_for_approval_and_touches_only_the_two_groups(): void
    {
        $rosters = $this->publishedRosters();

        $page = $this->page($rosters[0])
            ->callAction('edit')
            ->call('clickCell', $this->entry($rosters[0], 'موظف أ')->getKey())
            ->call('clickCell', $this->entry($rosters[4], 'موظف هـ')->getKey())
            ->assertSee('تعديلات لم تُعتمد');

        $this->assertSame(2, $this->draftCount());
        $this->assertSame(['موظف أ'], $this->shared('day'));

        $page->callAction('approve')->assertHasNoActionErrors();

        $this->assertSame(0, $this->draftCount());
        $this->assertSame(['موظف هـ'], $this->shared('day'));
    }

    public function test_the_changes_can_be_dropped_and_the_approved_roster_stays(): void
    {
        $rosters = $this->publishedRosters();

        $this->page($rosters[0])
            ->callAction('edit')
            ->call('clickCell', $this->entry($rosters[0], 'موظف أ')->getKey())
            ->call('clickCell', $this->entry($rosters[4], 'موظف هـ')->getKey())
            ->callAction('discardChanges');

        $this->assertSame(0, $this->draftCount());
        $this->assertSame($this->shift('day')->getKey(), $this->entry($rosters[0], 'موظف أ')->shift_type_id);
    }

    public function test_a_roster_never_approved_has_no_changes_to_drop(): void
    {
        $this->page($this->draftRosters()[0])->assertActionHidden('discardChanges')->assertActionHidden('edit');
    }

    public function test_only_those_whose_shifts_changed_are_told_of_the_new_version(): void
    {
        $rosters = $this->publishedRosters();
        $first = User::factory()->create(['is_active' => true]);
        $second = User::factory()->create(['is_active' => true]);
        $this->employee('موظف أ')->update(['user_id' => $first->getKey()]);
        $this->employee('موظف ج')->update(['user_id' => $second->getKey()]);
        $rosterOfC = $rosters[2];
        Notification::fake();

        $draft = app(RosterVersioner::class)->newDraft($rosters[0], $this->admin, 'تعديل');
        $this->findEntry($rosters[0], 'موظف أ')->update(['shift_type_id' => null, 'status' => 'off', 'starts_at' => null, 'ends_at' => null]);
        app(RosterApprover::class)->approve($draft, $this->admin);
        app(RosterApprover::class)->approve(app(RosterVersioner::class)->newDraft($rosterOfC, $this->admin, 'بلا تغيير'), $this->admin);

        Notification::assertSentTo($first, WorkforceNotification::class);
        Notification::assertNotSentTo($second, WorkforceNotification::class);
    }

    public function test_the_reason_given_for_a_change_stays_when_none_is_given_at_approval(): void
    {
        $roster = $this->publishedRosters()[0];
        $draft = app(RosterVersioner::class)->newDraft($roster, $this->admin, 'ظرف طارئ');

        app(RosterApprover::class)->approve($draft, $this->admin);

        $this->assertSame('ظرف طارئ', $draft->fresh()->reason);
    }

    public function test_a_refused_approval_names_the_person_and_the_day(): void
    {
        $roster = $this->draftRosters()[0];
        $second = $this->entry($roster, 'موظف أ', 1);
        $second->update(['starts_at' => $this->date(1).' 16:00', 'ends_at' => $this->date(1).' 23:59', 'shift_type_id' => $this->shift('last_night')->getKey()]);
        $third = $this->entry($roster, 'موظف أ', 2);
        $third->update(['starts_at' => $this->date(2).' 07:00', 'ends_at' => $this->date(2).' 15:00', 'shift_type_id' => $this->shift('day')->getKey()]);

        try {
            app(RosterApprover::class)->approveAll([$roster->latestVersion()], $this->admin, 'سبب');
            $this->fail('A shift too soon after the last one must be refused.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('موظف أ', $exception->errors()['rest'][0]);
            $this->assertStringContainsString('7/1', $exception->errors()['rest'][0]);
        }
    }

    public function test_someone_who_joins_after_the_first_day_is_named_and_added_from_the_start(): void
    {
        $groups = $this->fiveGroups();
        $this->member($groups[0], 'متأخر', $this->start()->addDays(3));
        $roster = $this->generate($groups[0]);

        $this->page($roster)
            ->assertSee('متأخر')
            ->callAction('bringForward')
            ->assertNotified('أُضيفت الأسماء من بداية الجدول');

        $this->assertNotNull($this->findEntry($roster, 'متأخر'));
    }

    public function test_a_picked_person_is_offered_rest_once_when_two_groups_rest(): void
    {
        $this->fiveGroups();
        $this->group('و', 2);
        $roster = app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin)['rosters'][0];

        $html = $this->page($roster)->call('clickCell', $this->entry($roster, 'موظف أ')->getKey())->html();

        // The two other shifts, rest and the cycle's day off.
        $this->assertSame(4, substr_count($html, 'نقل إلى هنا'));
    }

    public function test_a_group_shown_from_a_draft_of_another_period_is_named_as_such_and_not_as_missing(): void
    {
        $groups = $this->fiveGroups();
        $longer = $this->generate($groups[0], 10);
        $rosters = array_map(fn (WorkGroup $group): Roster => $this->generate($group), array_slice($groups, 1));

        $this->page($rosters[0])
            ->assertSee('موظف أ')
            ->assertDontSee('ليست في الجدول')
            ->assertSee('من جدول آخر لم يُعتمد')
            ->assertSee(ViewRoster::getUrl(['record' => $longer]));

        app(RosterApprover::class)->approve($longer->latestVersion(), $this->admin, 'اعتماد');

        $this->page($rosters[0])->assertSee('موظف أ')->assertDontSee('من جدول آخر لم يُعتمد');
    }

    public function test_a_group_without_a_roster_on_some_of_the_days_is_missing_until_the_names_are_updated(): void
    {
        $groups = $this->fiveGroups();
        $this->generate($groups[0], 2);
        $rosters = array_map(fn (WorkGroup $group): Roster => $this->generate($group), array_slice($groups, 1));

        $this->page($rosters[0])
            ->assertSee('ليست في الجدول')
            ->callAction('updateNames')
            ->assertDontSee('ليست في الجدول');

        $this->assertSame(2, Roster::query()->where('work_group_id', $groups[0]->getKey())->count());
    }

    public function test_updating_the_names_says_so_when_none_is_missing(): void
    {
        $this->page($this->draftRosters()[0])
            ->callAction('updateNames')
            ->assertNotified('كل الأسماء موجودة');
    }

    public function test_a_new_member_joins_an_approved_roster_as_a_change_waiting_for_approval(): void
    {
        $rosters = $this->publishedRosters();
        $this->member($rosters[0]->group, 'موظف جديد');

        $this->page($rosters[0])
            ->callAction('updateNames')
            ->assertSee('موظف جديد')
            ->assertSee('تعديلات لم تُعتمد');

        $this->assertSame(1, $this->draftCount());
        $this->assertNotContains('موظف جديد', $this->shared('day'));
    }

    public function test_a_group_added_later_joins_the_roster_on_the_next_free_place(): void
    {
        $this->group('أ');
        $roster = $this->generate($this->employee('موظف أ')->groupOn($this->start()));
        $new = WorkGroup::factory()->create(['name' => 'المجموعة ب']);
        $this->member($new, 'موظف ب');

        $this->page($roster)->callAction('updateNames')->assertSee('موظف ب');

        $this->assertSame(1, Roster::query()->where('work_group_id', $new->getKey())->count());
    }

    public function test_leave_is_given_from_the_roster_with_its_type_and_dates(): void
    {
        $roster = $this->publishedRosters()[0];
        $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();

        $this->page($roster)
            ->callAction('edit')
            ->call('clickCell', $this->entry($roster, 'موظف أ')->getKey())
            ->callAction('giveLeave', [
                'leave_type_id' => $annual->getKey(),
                'leave_from' => $this->date(),
                'leave_to' => $this->date(1),
            ], ['entry' => $this->entry($roster, 'موظف أ')->getKey()])
            ->assertHasNoActionErrors()
            ->assertSee('إجازة سنوية');

        $this->assertSame(1, LeaveRequest::query()->where('status', LeaveRequest::STATUS_APPROVED)->count());
        $this->assertSame([], $this->shared('day'));
    }

    public function test_a_supervisor_is_not_offered_a_type_only_the_admin_decides(): void
    {
        $roster = $this->draftRosters()[0];
        $supervisor = $this->userWithRole('supervisor');

        $page = $this->page($roster, $supervisor)->instance();

        $this->assertNotContains('وفاة', $page->leaveTypeOptions());
        $this->assertContains('سنوية', $page->leaveTypeOptions());
    }

    public function test_a_call_sign_is_changed_from_the_roster(): void
    {
        $roster = $this->draftRosters()[0];
        $sign = CallSign::query()->create(['code' => 'س9', 'sort_order' => 9, 'is_active' => true]);

        $this->page($roster)
            ->callAction('changeSign', ['call_sign_id' => $sign->getKey(), 'reason' => 'طلب المشرف'], ['entry' => $this->entry($roster, 'موظف أ')->getKey()])
            ->assertHasNoActionErrors()
            ->assertSee('س 9');
    }

    public function test_a_cover_is_suggested_from_every_group_and_not_from_those_resting(): void
    {
        $rosters = $this->draftRosters();
        $versions = app(RosterSelection::class)->period($rosters[0])[$this->date()];

        $names = app(RosterSuggester::class)
            ->candidates($versions, $this->start(), $this->employee('موظف د')->getKey())
            ->pluck('employee.full_name')
            ->all();

        $this->assertEqualsCanonicalizing(['موظف أ', 'موظف ب', 'موظف هـ'], $names);
    }

    public function test_opening_an_older_draft_of_the_period_opens_the_roster_in_use(): void
    {
        $group = $this->group('أ');
        $old = $this->generate($group);
        $new = $this->generate($group);

        $this->assertSame($new->getKey(), $this->page($old)->instance()->getRecord()->getKey());
    }

    public function test_creating_a_roster_never_asks_for_a_group_and_makes_one_for_all_of_them(): void
    {
        $this->fiveGroups();

        Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->mountAction('generate')
            ->assertDontSee('جميع المجموعات')
            ->setActionData(['period_start' => $this->date(), 'period_end' => $this->date(4)])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame(5, Roster::query()->count());
        $this->assertSame(1, Roster::query()->distinct()->count('period_start'));
    }

    public function test_the_create_window_starts_after_the_last_roster(): void
    {
        $this->draftRosters(days: 27);

        Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->mountAction('generate')
            ->assertActionDataSet(['period_start' => '2027-02-01', 'period_end' => '2027-02-28']);
    }

    public function test_a_period_with_a_roster_on_every_day_is_refused_and_changes_nothing(): void
    {
        $this->publishedRosters();

        Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->callAction('generate', ['period_start' => $this->date(1), 'period_end' => $this->date(3)])
            ->assertNotified('لم يُنشأ الجدول');

        $this->assertSame(5, Roster::query()->count());
    }

    public function test_a_minimum_counts_only_on_the_days_the_group_works_that_shift(): void
    {
        $roster = $this->draftRosters()[0];
        app(PatternAssignments::class)->setMinimums($roster->group, [$this->shift('day')->getKey() => 1, $this->shift('last_night')->getKey() => 2]);

        $shortages = app(RosterChecker::class)->check($roster->latestVersion())['understaffed'];

        $this->assertSame([[$this->date(2), 1]], array_map(fn (array $shortage): array => [$shortage['date'], $shortage['count']], $shortages));

        $this->approveLeave($this->employee('موظف أ'), 'annual', 0, 0);
        $shortages = app(RosterChecker::class)->check($roster->latestVersion())['understaffed'];

        $this->assertSame([[$this->date(0), 0], [$this->date(2), 1]], array_map(fn (array $shortage): array => [$shortage['date'], $shortage['count']], $shortages));
    }

    public function test_a_shift_below_its_minimum_is_listed_with_the_approval(): void
    {
        $rosters = $this->draftRosters();
        app(PatternAssignments::class)->setMinimums($rosters[0]->group, [$this->shift('day')->getKey() => 3]);

        $this->page($rosters[0])
            ->mountAction('approve')
            ->assertMountedActionModalSee('نوبة نهار: 1 من 3')
            ->callMountedAction()
            ->assertHasActionErrors(['reason']);

        $this->assertSame(5, $this->draftCount());
    }
}
