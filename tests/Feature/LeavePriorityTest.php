<?php

namespace Tests\Feature;

use App\Filament\Pages\DailySheetPage;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Services\DailySheet;
use App\Services\LeaveLedger;
use App\Services\LeavePriority;
use App\Services\RosterApprover;
use App\Services\RosterEditor;
use App\Services\RosterGenerator;
use App\Services\RosterSelection;
use App\Services\RosterVersioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * Who is owed a leave on a day, those whose days off were cut first, and giving it to the ones chosen. On the first day
 * «أ», «د» and «هـ» are on shift, «ج» rests and «ب» is on the cycle's day off.
 */
class LeavePriorityTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    /** @var array<string, Roster> By the letter of the group. */
    private array $rosters;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-04 08:00');
        $this->setUpRosters();
        $this->actingAs($this->admin);
        $this->rosters = array_combine(['أ', 'ب', 'ج', 'د', 'هـ'], $this->publishedRosters(10));
        $this->rosters['أ']->group->newQuery()->update(['max_concurrent_leaves' => 5]);
    }

    private function balance(string $name, string $type): int
    {
        return app(LeaveLedger::class)->balance($this->employee($name), LeaveType::query()->where('code', $type)->firstOrFail());
    }

    private function add(string $name, string $type, int $days): void
    {
        app(LeaveLedger::class)->adjust($this->employee($name), LeaveType::query()->where('code', $type)->firstOrFail(), $days, 'إضافة', $this->admin);
    }

    /** Puts someone on the day shift on a day off of theirs, and approves it. */
    private function cut(string $letter, int $offset): void
    {
        app(RosterVersioner::class)->newDraft($this->rosters[$letter], $this->admin, 'تعديل');
        app(RosterEditor::class)->setShift($this->entry($this->rosters[$letter], 'موظف '.$letter, $offset), $this->shift('day'), 'سبب');
        app(RosterApprover::class)->approve($this->rosters[$letter]->latestVersion(), $this->admin, 'اعتماد');
    }

    /** @return Collection<int, array<string, mixed>> */
    private function owed(int $offset = 0): Collection
    {
        $day = $this->start()->addDays($offset);

        return app(LeavePriority::class)->on($day, app(RosterSelection::class)->newest($day, $day)[$day->toDateString()]);
    }

    private function page(string $letter = 'أ'): Testable
    {
        return Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $this->rosters[$letter]->getKey()])
            ->set('dayDate', $this->date());
    }

    private function choose(Testable $page, string ...$names): Testable
    {
        return $page->mountAction('leavePriority', ['date' => $this->date()])
            ->setActionData(['employees' => array_map(fn (string $name): string => (string) $this->employee($name)->getKey(), $names)]);
    }

    public function test_only_those_with_compensatory_or_extra_days_are_listed(): void
    {
        $this->add('موظف أ', 'compensatory', 1);
        $this->add('موظف د', 'extra', 2);
        $this->add('موظف هـ', 'annual', 30);

        $owed = $this->owed();

        $this->assertSame(['موظف أ', 'موظف د'], $owed->pluck('name')->all());
        $this->assertSame([[1, 0], [0, 2]], $owed->map(fn (array $row): array => [$row['compensatory'], $row['extra']])->all());
    }

    public function test_those_whose_days_off_were_cut_come_before_those_with_extra_leave(): void
    {
        $this->add('موظف أ', 'extra', 9);
        $this->add('موظف د', 'compensatory', 1);
        $this->add('موظف هـ', 'compensatory', 3);

        $this->assertSame(['موظف هـ', 'موظف د', 'موظف أ'], $this->owed()->pluck('name')->all());
    }

    public function test_between_two_with_the_same_days_the_one_cut_first_comes_first(): void
    {
        $this->cut('أ', 4);
        $this->cut('د', 2);

        $owed = $this->owed();

        $this->assertSame(['موظف د', 'موظف أ'], $owed->pluck('name')->all());
        $this->assertSame([$this->date(2), $this->date(4)], $owed->pluck('since')->all());
    }

    public function test_a_day_already_made_up_for_no_longer_counts(): void
    {
        $this->cut('د', 2);
        $this->cut('د', 7);
        $this->approveLeave($this->employee('موظف د'), 'compensatory', 3, 3);

        $this->assertSame([[1, $this->date(7)]], $this->owed()->map(fn (array $row): array => [$row['compensatory'], $row['since']])->all());
    }

    public function test_those_with_no_shift_that_day_come_last_and_cannot_be_chosen(): void
    {
        $this->add('موظف ج', 'compensatory', 9);
        $this->add('موظف أ', 'extra', 1);

        $this->assertSame([['موظف أ', true], ['موظف ج', false]], $this->owed()->map(fn (array $row): array => [$row['name'], $row['can_take']])->all());

        $this->choose($this->page(), 'موظف ج')->callMountedAction()->assertHasActionErrors(['employees']);

        $this->assertSame(0, LeaveRequest::query()->count());
    }

    public function test_those_chosen_go_on_leave_and_a_day_is_taken_from_each(): void
    {
        $this->add('موظف أ', 'compensatory', 2);
        $this->add('موظف أ', 'extra', 1);
        $this->add('موظف د', 'extra', 1);
        $this->add('موظف هـ', 'extra', 1);

        $this->choose($this->page(), 'موظف أ', 'موظف د')->callMountedAction()->assertHasNoActionErrors()->assertNotified('اعتُمدت الإجازة');

        $this->assertSame([1, 1], [$this->balance('موظف أ', 'compensatory'), $this->balance('موظف أ', 'extra')]);
        $this->assertSame([0, 1], [$this->balance('موظف د', 'extra'), $this->balance('موظف هـ', 'extra')]);

        $shifts = collect(app(DailySheet::class)->build($this->start())['shifts']);
        $this->assertEqualsCanonicalizing(
            [['موظف أ', 'إجازة تعويضية'], ['موظف د', 'إجازة إضافية']],
            $shifts->flatMap(fn (array $shift): array => $shift['away'])->map(fn (array $cell): array => [$cell['name'], $cell['code']])->all(),
        );
    }

    public function test_a_leave_given_while_the_roster_is_being_edited_is_in_the_draft_too(): void
    {
        app(RosterVersioner::class)->newDraft($this->rosters['أ'], $this->admin, 'تعديل');
        $this->add('موظف أ', 'compensatory', 1);

        $this->choose($this->page(), 'موظف أ')->callMountedAction()->assertNotified('اعتُمدت الإجازة');

        $this->assertFalse($this->rosters['أ']->latestVersion()->isApproved());
        $this->assertSame(RosterEntry::STATUS_LEAVE, $this->entry($this->rosters['أ'], 'موظف أ')->status);
        $this->assertSame(RosterEntry::STATUS_LEAVE, $this->rosters['أ']->publishedVersion()->entries()
            ->where('employee_id', $this->employee('موظف أ')->getKey())->whereDate('work_date', $this->date())->sole()->status);
        $this->assertSame(0, $this->balance('موظف أ', 'compensatory'));
    }

    public function test_the_window_is_all_in_arabic(): void
    {
        $this->add('موظف أ', 'compensatory', 1);

        $this->page()->mountAction('leavePriority', ['date' => $this->date()])
            ->assertMountedActionModalSee('موظف أ')
            ->assertMountedActionModalDontSee('Employees');
    }

    public function test_someone_already_on_leave_is_not_offered_again(): void
    {
        $this->add('موظف أ', 'compensatory', 2);
        $this->choose($this->page(), 'موظف أ')->callMountedAction();

        $row = $this->owed()->sole();
        $this->assertSame([false, 'إجازة تعويضية'], [$row['can_take'], $row['state']]);
    }

    public function test_a_reason_is_asked_when_those_chosen_together_pass_the_limit(): void
    {
        $group = $this->rosters['أ']->group;
        $group->update(['max_concurrent_leaves' => 1]);
        $this->member($group, 'موظف و');
        app(RosterGenerator::class)->updateNames($this->rosters['أ'], $this->admin);
        app(RosterApprover::class)->approveAll([$this->rosters['أ']->latestVersion()], $this->admin, 'اعتماد');
        $this->add('موظف أ', 'extra', 1);
        $this->add('موظف و', 'extra', 1);

        $this->choose($this->page(), 'موظف أ')->assertMountedActionModalDontSee('سبب الاستثناء');
        $page = $this->choose($this->page(), 'موظف أ', 'موظف و')
            ->assertMountedActionModalSee('عدد المجازين في المجموعة أ سيصبح 2 والحد 1.')
            ->callMountedAction()
            ->assertHasActionErrors(['reason']);
        $this->assertSame(0, LeaveRequest::query()->count());

        $page->setActionData(['reason' => 'الحركة خفيفة'])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(2, LeaveRequest::query()->where('status', LeaveRequest::STATUS_APPROVED)->count());
    }

    public function test_the_button_is_beside_the_date_on_the_roster_and_the_shared_sheet(): void
    {
        $this->page()->assertSee('مستحقو الإجازة');

        Livewire::actingAs($this->admin)->test(DailySheetPage::class)->set('dayDate', $this->date())
            ->assertSee('مستحقو الإجازة')
            ->mountAction('leavePriority', ['date' => $this->date()])
            ->assertMountedActionModalSee('لا يوجد من له رصيد');
    }

    public function test_only_those_who_approve_leave_see_it(): void
    {
        $user = $this->userWithRole('admin');
        $user->syncRoles([]);
        $user->givePermissionTo(['rosters.manage', 'employees.view']);

        Livewire::actingAs($user)->test(ViewRoster::class, ['record' => $this->rosters['أ']->getKey()])
            ->set('dayDate', $this->date())
            ->assertDontSee('مستحقو الإجازة')
            ->assertActionHidden('leavePriority', ['date' => $this->date()]);
    }

    public function test_a_deleted_employee_is_not_listed(): void
    {
        $this->add('موظف أ', 'compensatory', 2);
        Employee::query()->where('full_name', 'موظف أ')->sole()->delete();

        $this->assertSame([], $this->owed()->all());
    }
}
