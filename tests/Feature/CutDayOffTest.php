<?php

namespace Tests\Feature;

use App\Filament\Pages\DailySheetPage;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\WorkGroup;
use App\Services\CoverService;
use App\Services\DailySheet;
use App\Services\DayNotes;
use App\Services\LeaveLedger;
use App\Services\RosterApprover;
use App\Services\RosterEditor;
use App\Services\RosterVersioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * Someone given a shift on their own day off is marked on the schedules, with what was cut under their name. On the
 * first day «ج» is on rest and «ب» on the cycle's day off.
 */
class CutDayOffTest extends TestCase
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

    /** Puts the member of a group on a shift, or back on a day off, in the group's draft. */
    private function move(string $letter, ?string $shift, ?string $offLabel = null): RosterEntry
    {
        app(RosterVersioner::class)->newDraft($this->rosters[$letter], $this->admin, 'تعديل');

        return app(RosterEditor::class)->setShift(
            $this->entry($this->rosters[$letter], 'موظف '.$letter),
            $shift === null ? null : $this->shift($shift),
            'سبب',
            $offLabel,
        );
    }

    /** @param  list<int>  $uncompensated */
    private function approve(string $letter, array $uncompensated = []): void
    {
        app(RosterApprover::class)->approveAll([$this->rosters[$letter]->latestVersion()], $this->admin, 'اعتماد', $uncompensated);
    }

    private function cover(string $letter, string $shift): void
    {
        $covers = app(CoverService::class);
        $group = WorkGroup::query()->where('name', 'المجموعة '.$letter)->firstOrFail();

        $covers->approve($covers->request($this->employee('موظف '.$letter), $group, $this->shift($shift), $this->start(), 'نقص', $this->admin), $this->admin);
    }

    /** @return array<string, ?string> What the shared sheet of the first day writes under each name on the day shift. */
    private function marks(): array
    {
        $shifts = array_column(app(DailySheet::class)->build($this->start())['shifts'], null, 'code');

        return collect($shifts['day']['people'])->pluck('cut', 'name')->sortKeys()->all();
    }

    private function balance(Employee $employee): int
    {
        return app(LeaveLedger::class)->balance($employee, LeaveType::query()->where('code', 'compensatory')->firstOrFail());
    }

    public function test_the_shared_sheet_says_which_day_off_was_cut(): void
    {
        $this->move('ب', 'day');
        $this->move('ج', 'day');
        $this->approve('ب');
        $this->approve('ج');

        $this->assertSame(['موظف أ' => null, 'موظف ب' => 'مقطوعة الإجازة', 'موظف ج' => 'مقطوعة الراحة'], $this->marks());
    }

    public function test_the_sheet_gives_them_a_colour_of_their_own_also_with_a_task(): void
    {
        $this->move('ج', 'day');
        $this->approve('ج');
        app(DayNotes::class)->write($this->start(), [$this->employee('موظف أ')->getKey(), $this->employee('موظف ج')->getKey()], 'توزيع المطاط', $this->admin);

        $html = view('reports.daily-sheet-body', ['sheet' => app(DailySheet::class)->build($this->start())])->render();

        $this->assertMatchesRegularExpression('~<td class="name noted"[^>]*>موظف أ\s*<br><span[^>]*>توزيع المطاط</span></td>~u', $html);
        $this->assertMatchesRegularExpression('~<td class="name cut"[^>]*>موظف ج<br><span[^>]*>مقطوعة الراحة</span>\s*<br><span[^>]*>توزيع المطاط</span></td>~u', $html);
    }

    public function test_a_change_of_a_working_day_is_not_marked(): void
    {
        $this->move('د', 'day');
        $this->approve('د');

        $this->assertSame(['موظف أ' => null, 'موظف د' => null], $this->marks());
    }

    public function test_the_mark_goes_when_the_day_off_is_given_back(): void
    {
        $this->move('ج', 'day');
        $this->move('ج', null, RosterEntry::REST);
        $this->move('أ', 'first_night');
        $this->move('أ', 'day');

        $this->assertNull($this->entry($this->rosters['ج'], 'موظف ج')->cutLabel());
        $this->assertNull($this->entry($this->rosters['أ'], 'موظف أ')->cutLabel());
    }

    public function test_someone_who_covers_on_their_day_off_has_both_marks(): void
    {
        $this->cover('ج', 'day');

        $this->assertSame('مقطوعة الراحة', $this->marks()['موظف ج']);
        Livewire::test(DailySheetPage::class)->set('dayDate', $this->date())->assertSee('تغطية، مقطوعة الراحة');
    }

    public function test_someone_left_out_of_the_compensation_is_still_marked_and_never_gets_the_day(): void
    {
        $entry = $this->move('ج', 'day');
        $this->approve('ج', [$entry->getKey()]);

        $this->assertSame('مقطوعة الراحة', $this->marks()['موظف ج']);
        $this->assertSame(0, $this->balance($this->employee('موظف ج')));

        $this->move('ج', 'first_night');
        $this->approve('ج');

        $this->assertSame(0, $this->balance($this->employee('موظف ج')));
    }

    public function test_a_day_off_given_back_and_cut_again_counts_after_it_was_left_out(): void
    {
        $this->approve('ج', [$this->move('ج', 'day')->getKey()]);
        $this->move('ج', null, RosterEntry::REST);
        $this->approve('ج');
        $this->move('ج', 'day');
        $this->approve('ج');

        $this->assertSame(1, $this->balance($this->employee('موظف ج')));
    }

    public function test_a_leave_on_the_day_that_was_cut_takes_the_mark_away(): void
    {
        $this->move('ج', 'day');
        $this->approve('ج');
        $this->approveLeave($this->employee('موظف ج'), 'annual', 0, 0);

        $this->assertSame(['موظف أ' => null], $this->marks());
        $this->assertNull($this->entry($this->rosters['ج'], 'موظف ج')->cutLabel());
    }

    public function test_the_roster_page_marks_them_before_the_approval_in_the_day_and_in_the_month(): void
    {
        $this->move('ج', 'day');

        Livewire::test(ViewRoster::class, ['record' => $this->rosters['ج']->getKey()])
            ->set('dayDate', $this->date())
            ->assertSeeHtml('ui-person is-cut')
            ->assertSee('مقطوعة الراحة')
            ->set('gridMode', 'month')
            ->assertSeeHtml('kind-day is-cut')
            ->assertSee('نهار، مقطوعة الراحة');
    }

    public function test_the_update_marks_those_moved_before_it_and_gives_them_no_day(): void
    {
        $this->move('ب', 'day');
        $this->move('د', 'day');
        $this->cover('ج', 'day');
        $update = require database_path('migrations/2026_12_31_100000_mark_days_off_cut_before.php');
        $update->down();
        RosterEntry::query()->update(['own_day_off' => null]);

        $update->up();

        $marks = fn (string $letter): ?string => $this->entry($this->rosters[$letter], 'موظف '.$letter)->cutLabel();
        $this->assertSame([null, 'مقطوعة الإجازة', 'مقطوعة الراحة', null], array_map($marks, ['أ', 'ب', 'ج', 'د']));

        $this->approve('ب');
        $this->assertSame(0, $this->balance($this->employee('موظف ب')));
    }
}
