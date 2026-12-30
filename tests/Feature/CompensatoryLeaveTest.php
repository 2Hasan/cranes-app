<?php

namespace Tests\Feature;

use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Models\CoverAssignment;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Roster;
use App\Models\ShiftType;
use App\Models\WorkGroup;
use App\Services\CoverService;
use App\Services\LeaveLedger;
use App\Services\LeaveRequests;
use App\Services\LeaveStatement;
use App\Services\RosterApprover;
use App\Services\RosterEditor;
use App\Services\RosterVersioner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * A day off that is given a shift is added to the compensatory leave once the roster is approved, and a compensatory
 * leave given from the roster is taken from it. On the first day «ج» is on rest and «ب» on the cycle's day off.
 */
class CompensatoryLeaveTest extends TestCase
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
        $this->rosters = array_combine(['أ', 'ب', 'ج', 'د', 'هـ'], $this->publishedRosters());
    }

    private function balance(string $name, string $type = 'compensatory'): int
    {
        return app(LeaveLedger::class)->balance($this->employee($name), LeaveType::query()->where('code', $type)->firstOrFail());
    }

    /** @return list<string> Why the balance of someone changed, the oldest first. */
    private function reasons(string $name): array
    {
        return LeaveLedgerEntry::query()->where('employee_id', $this->employee($name)->getKey())->orderBy('id')->pluck('reason')->all();
    }

    /** Puts someone on a shift, or off with no code, in the draft of their group. */
    private function move(string $letter, ?string $shift, int $offset = 0, ?string $offLabel = null): void
    {
        app(RosterEditor::class)->setShift(
            $this->entry($this->draft($letter), 'موظف '.$letter, $offset),
            $shift === null ? null : $this->shift($shift),
            'سبب',
            $offLabel,
        );
    }

    private function draft(string $letter): Roster
    {
        app(RosterVersioner::class)->newDraft($this->rosters[$letter], $this->admin, 'تعديل');

        return $this->rosters[$letter];
    }

    private function approve(string ...$letters): void
    {
        foreach ($letters as $letter) {
            app(RosterApprover::class)->approve($this->rosters[$letter]->latestVersion(), $this->admin, 'اعتماد');
        }
    }

    private function page(string $letter = 'أ'): Testable
    {
        return Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $this->rosters[$letter]->getKey()])
            ->set('dayDate', $this->date());
    }

    public function test_a_shift_on_a_day_of_rest_adds_a_day_when_the_roster_is_approved(): void
    {
        $this->move('ج', 'day');
        $this->assertSame(0, $this->balance('موظف ج'));

        $this->approve('ج');

        $this->assertSame(1, $this->balance('موظف ج'));
        $this->assertSame(['العمل يوم الثلاثاء 5/1/2027 بدلاً من راحة'], $this->reasons('موظف ج'));
    }

    public function test_a_shift_on_the_cycles_day_off_adds_a_day_too(): void
    {
        $this->move('ب', 'day');
        $this->approve('ب');

        $this->assertSame(1, $this->balance('موظف ب'));
        $this->assertSame(['العمل يوم الثلاثاء 5/1/2027 بدلاً من إجازة شفت'], $this->reasons('موظف ب'));
    }

    public function test_later_approvals_do_not_add_the_same_day_again(): void
    {
        $this->move('ج', 'day');
        $this->approve('ج');
        $this->move('ج', 'first_night');
        $this->approve('ج');
        $this->approveLeave($this->employee('موظف أ'), 'annual', 0, 0);

        $this->assertSame(1, $this->balance('موظف ج'));
    }

    public function test_getting_the_day_off_back_takes_the_day_back_and_cutting_it_again_returns_it(): void
    {
        $this->move('ج', 'day');
        $this->approve('ج');
        $this->move('ج', null, offLabel: 'راحة');
        $this->approve('ج');

        $this->assertSame(0, $this->balance('موظف ج'));

        $this->move('ج', 'day');
        $this->approve('ج');

        $this->assertSame(1, $this->balance('موظف ج'));
    }

    public function test_someone_given_rest_and_then_their_shift_back_has_lost_no_day_off(): void
    {
        $this->move('أ', null, offLabel: 'راحة');
        $this->approve('أ');
        $this->move('أ', 'day');
        $this->approve('أ');

        $this->assertSame(0, $this->balance('موظف أ'));
        $this->assertSame([], $this->reasons('موظف أ'));
    }

    public function test_a_swap_adds_a_day_only_for_the_one_who_was_off(): void
    {
        $this->draft('أ');
        $this->draft('ج');
        app(RosterEditor::class)->swap($this->entry($this->rosters['أ'], 'موظف أ'), $this->entry($this->rosters['ج'], 'موظف ج'), 'سبب');
        $this->approve('أ', 'ج');

        $this->assertSame([0, 1], [$this->balance('موظف أ'), $this->balance('موظف ج')]);
    }

    public function test_moving_ones_own_day_off_to_another_day_is_not_a_cut(): void
    {
        $this->draft('ج');
        // «ج» rests on the first day, is off on the second and is on day on the third.
        app(RosterEditor::class)->swap($this->entry($this->rosters['ج'], 'موظف ج'), $this->entry($this->rosters['ج'], 'موظف ج', 2), 'سبب');
        $this->approve('ج');

        $this->assertSame(0, $this->balance('موظف ج'));

        $this->move('ج', 'day', 2);
        $this->approve('ج');

        $this->assertSame(1, $this->balance('موظف ج'));
    }

    public function test_an_undone_move_leaves_nothing_to_add(): void
    {
        $page = $this->page('ج')->callAction('edit')->call('clickCell', $this->entry($this->rosters['ج'], 'موظف ج')->getKey());

        $page->call('moveHere', $this->date(), $this->shift('day')->getKey())->assertSee('تُحتسب إجازة تعويضية عند الاعتماد: موظف ج');
        $page->call('undoLastSwap');
        $this->move('ج', 'day', 2);
        $this->approve('ج');

        $this->assertSame(0, $this->balance('موظف ج'));
    }

    public function test_the_approval_lists_who_gets_a_day_and_one_left_out_gets_none(): void
    {
        $this->move('ج', 'day');
        $this->move('ب', 'day');

        $page = $this->page()->mountAction('approve')
            ->assertMountedActionModalSee('إجازة تعويضية')
            ->assertMountedActionModalSee('موظف ج، الثلاثاء 5/1 (راحة)')
            ->assertMountedActionModalSee('موظف ب، الثلاثاء 5/1 (إجازة شفت)');

        $page->setActionData(['compensated' => [(string) $this->entry($this->rosters['ب'], 'موظف ب')->getKey()], 'reason' => 'اتفاق بينهما'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame([1, 0], [$this->balance('موظف ب'), $this->balance('موظف ج')]);

        $this->move('ج', 'first_night');
        $this->approve('ج');
        $this->assertSame(0, $this->balance('موظف ج'));
    }

    public function test_everyone_listed_gets_a_day_when_nothing_is_changed(): void
    {
        $this->move('ج', 'day');

        $this->page()->callAction('approve')->assertHasNoActionErrors();

        $this->assertSame(1, $this->balance('موظف ج'));
    }

    public function test_a_day_already_added_is_not_listed_again(): void
    {
        $this->move('ج', 'day');
        $this->approve('ج');
        $this->move('أ', 'first_night');

        $this->page()->mountAction('approve')->assertMountedActionModalDontSee('إجازة تعويضية');
    }

    public function test_covering_on_a_day_off_adds_a_day_and_deleting_the_cover_takes_it_back(): void
    {
        $cover = $this->cover('ج', $this->ownGroup('ج'), 'day');

        $this->assertSame(1, $this->balance('موظف ج'));

        app(CoverService::class)->delete($cover, $this->admin);

        $this->assertSame(0, $this->balance('موظف ج'));
    }

    public function test_covering_for_another_group_on_a_day_off_adds_a_day_as_well(): void
    {
        $this->cover('ج', $this->ownGroup('أ'), 'day');

        $this->assertSame(1, $this->balance('موظف ج'));
        $this->assertSame(['العمل يوم الثلاثاء 5/1/2027 بدلاً من راحة'], $this->reasons('موظف ج'));
    }

    public function test_covering_after_ones_own_shift_is_not_a_day_off_cut(): void
    {
        // «أ» works the day shift, and covers the last night on the same day.
        $this->cover('أ', $this->ownGroup('د'), 'last_night', confirmed: true);

        $this->assertSame(0, $this->balance('موظف أ'));
    }

    public function test_deleting_the_roster_takes_back_the_days_still_to_come_and_keeps_the_worked_ones(): void
    {
        $this->move('ج', 'day');
        $this->move('ج', 'day', 1);
        $this->approve('ج');
        $this->assertSame(2, $this->balance('موظف ج'));

        $this->travelTo('2027-01-06 05:00');
        app(RosterVersioner::class)->deletePeriod($this->rosters['ج'], $this->admin, 'جدول خطأ');

        $this->assertSame(1, $this->balance('موظف ج'));
    }

    public function test_a_compensatory_leave_from_the_roster_is_taken_from_the_balance(): void
    {
        $this->move('ج', 'day');
        $this->approve('ج');

        $leave = $this->give('ج', 2, 'compensatory');
        $this->assertSame(0, $this->balance('موظف ج'));

        app(LeaveRequests::class)->cancel($leave, $this->admin, 'رجع للعمل');
        $this->assertSame(1, $this->balance('موظف ج'));
    }

    public function test_leave_on_the_very_day_that_was_cut_leaves_the_balance_even(): void
    {
        $this->move('ج', 'day');
        $this->approve('ج');
        $this->give('ج', 0, 'compensatory');

        $this->assertSame(0, $this->balance('موظف ج'));
    }

    public function test_cancelling_a_leave_that_took_nothing_from_the_balance_adds_nothing(): void
    {
        $type = LeaveType::query()->where('code', 'compensatory')->firstOrFail();
        $type->update(['has_balance' => false]);
        $leave = $this->approveLeave($this->employee('موظف أ'), 'compensatory', 0, 0);
        $type->update(['has_balance' => true]);

        app(LeaveRequests::class)->cancel($leave->fresh(), $this->admin, 'خطأ');

        $this->assertSame(0, $this->balance('موظف أ'));
    }

    public function test_the_added_and_taken_days_are_in_the_employees_statement(): void
    {
        $this->move('ج', 'day');
        $this->move('ج', 'day', 1);
        $this->approve('ج');
        $this->move('ج', null, 1, 'إجازة شفت');
        $this->approve('ج');
        $this->give('ج', 2, 'compensatory');

        $balance = collect(app(LeaveStatement::class)->build($this->employee('موظف ج'), CarbonImmutable::today())['balances'])->firstWhere('type', 'تعويضية');

        $this->assertSame(['type' => 'تعويضية', 'added' => 1, 'deducted' => 1, 'remaining' => 0], $balance);
    }

    public function test_the_leave_window_says_what_the_balance_will_be(): void
    {
        $this->move('ج', 'day');
        $this->approve('ج');
        $entry = $this->entry($this->rosters['ج'], 'موظف ج', 2);

        $this->page('ج')
            ->mountAction('giveLeave', ['entry' => $entry->getKey()])
            ->setActionData(['leave_type_id' => LeaveType::query()->where('code', 'compensatory')->value('id')])
            ->assertMountedActionModalSee('الرصيد الآن: يوم واحد، وبعد هذه الإجازة: 0.')
            ->setActionData(['leave_type_id' => LeaveType::query()->where('code', 'sick')->value('id')])
            ->assertMountedActionModalSee('لا رصيد لهذا النوع، فلا يُخصم شيء.');
    }

    public function test_an_extra_leave_is_given_from_the_roster_with_its_reason(): void
    {
        $leave = $this->give('ج', 2, 'extra', 'مكافأة على حملة المرور');

        $this->assertSame('مكافأة على حملة المرور', $leave->notes);
        $this->assertSame(-1, $this->balance('موظف ج', 'extra'));

        $this->view('filament.leave.requests', ['requests' => LeaveRequest::query()->with('leaveType')->get()])
            ->assertSee('إجازة إضافية')
            ->assertSee('مكافأة على حملة المرور');
    }

    public function test_the_reason_of_an_exception_is_asked_only_when_there_is_a_warning(): void
    {
        $this->rosters['ج']->group->update(['max_concurrent_leaves' => 5]);
        $entry = $this->entry($this->rosters['ج'], 'موظف ج', 2);
        $data = ['leave_type_id' => LeaveType::query()->where('code', 'compensatory')->value('id')];

        $page = $this->page('ج')->mountAction('giveLeave', ['entry' => $entry->getKey()])
            ->setActionData($data)
            ->assertMountedActionModalDontSee('سبب الاستثناء');
        $page->unmountAction();

        $this->rosters['ج']->group->update(['max_concurrent_leaves' => 0]);

        $this->page('ج')->mountAction('giveLeave', ['entry' => $entry->getKey()])
            ->setActionData($data)
            ->assertMountedActionModalSee('سبب الاستثناء')
            ->assertMountedActionModalSee('عدد المجازين')
            ->callMountedAction()
            ->assertHasActionErrors(['reason']);
    }

    private function ownGroup(string $letter): WorkGroup
    {
        return $this->rosters[$letter]->group;
    }

    private function cover(string $letter, WorkGroup $group, string $shift, bool $confirmed = false): CoverAssignment
    {
        $covers = app(CoverService::class);
        $type = ShiftType::query()->where('code', $shift)->firstOrFail();

        return $covers->approve(
            $covers->request($this->employee('موظف '.$letter), $group, $type, $this->start(), 'نقص', $this->admin, $confirmed),
            $this->admin,
        );
    }

    /** Gives a leave of one day from the page of the roster. */
    private function give(string $letter, int $offset, string $type, ?string $notes = null): LeaveRequest
    {
        $this->page($letter)
            ->callAction('edit')
            ->callAction('giveLeave', [
                'leave_type_id' => LeaveType::query()->where('code', $type)->value('id'),
                'leave_from' => $this->date($offset),
                'leave_to' => $this->date($offset),
                'notes' => $notes,
            ], ['entry' => $this->entry($this->rosters[$letter], 'موظف '.$letter, $offset)->getKey()])
            ->assertHasNoActionErrors();

        return LeaveRequest::query()->latest('id')->firstOrFail();
    }
}
