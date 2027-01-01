<?php

namespace Tests\Feature;

use App\Filament\Pages\DailySheetPage;
use App\Models\RosterEntry;
use App\Models\ShiftType;
use App\Services\DailySheet;
use App\Services\RosterApprover;
use App\Services\RosterEditor;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View as Views;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * The shared sheet lists those on leave unless it is asked not to. On the first day «أ» is on day, «هـ» on first night,
 * «د» on last night, «ج» rests and «ب» is on the cycle's day off.
 */
class SheetLeaveOptionTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    /** «أ» misses the day shift for a leave, «ج» is on leave on a rest day and «د» is absent from the last night. */
    private function publishedWithLeaves(): void
    {
        $rosters = $this->publishedRosters();
        $this->approveLeave($this->employee('موظف أ'), 'annual', 0, 0);
        $this->approveLeave($this->employee('موظف ج'), 'sick', 0, 0);
        $this->entry($rosters[3], 'موظف د')->update(['status' => RosterEntry::STATUS_ABSENT]);
    }

    /** @return array<string, string> What is written beside each one away from their shift. */
    private function away(array $sheet): array
    {
        return array_column(array_merge(...array_column($sheet['shifts'], 'away')), 'code', 'name');
    }

    private function page(): Testable
    {
        return Livewire::actingAs($this->admin)->test(DailySheetPage::class)->set('dayDate', $this->date());
    }

    public function test_those_on_leave_are_left_out_when_asked_and_someone_absent_stays(): void
    {
        $this->publishedWithLeaves();

        [$with] = app(DailySheet::class)->between($this->start(), $this->start());
        [$without] = app(DailySheet::class)->between($this->start(), $this->start(), withLeave: false);

        $this->assertEqualsCanonicalizing(['موظف أ', 'موظف ج', 'موظف د'], array_keys($this->away($with)));
        $this->assertSame(['موظف د' => 'غياب'], $this->away($without));
        $this->assertEqualsCanonicalizing(['موظف د', 'موظف هـ'], collect($without['lines'])->flatten(1)->filter()->pluck('name')->all());
        $this->assertNotContains('موظف ج', collect($without['off'])->pluck('people')->flatten(1)->pluck('name')->all(), 'On leave is not a rest.');
    }

    public function test_an_added_shift_has_no_empty_column_when_the_only_one_on_it_is_on_leave(): void
    {
        $extra = ShiftType::query()->create(['code' => 'four', 'name' => '4 الى 12', 'starts_at' => '16:00', 'ends_at' => '00:00', 'color' => 'teal', 'is_active' => true]);
        $group = $this->group('أ');
        $this->member($group, 'زميل أ');
        $roster = $this->generate($group);
        app(RosterEditor::class)->setShift($this->entry($roster, 'زميل أ'), $extra, 'مساعدة');
        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin, 'اعتماد');
        $this->approveLeave($this->employee('زميل أ'), 'sick', 0, 0);

        [$without] = app(DailySheet::class)->between($this->start(), $this->start(), withLeave: false);

        $this->assertSame(['نهار', 'أول ليل', 'آخر ليل'], array_column($without['shifts'], 'name'));
    }

    public function test_the_page_lists_them_until_the_option_is_turned_off_and_remembers_it(): void
    {
        $this->publishedWithLeaves();

        $this->page()
            ->assertSee('إظهار من في إجازة')
            ->assertSee('موظف أ')
            ->set('withLeave', false)
            ->assertDontSee('موظف أ')
            ->assertSee('موظف هـ');

        $this->page()->assertSet('withLeave', false)->assertDontSee('موظف أ');
    }

    public function test_the_pdf_follows_the_option(): void
    {
        $this->publishedWithLeaves();
        $printed = [];
        Views::composer('reports.daily-sheet-days', function (View $view) use (&$printed): void {
            $printed = array_keys($this->away($view->getData()['pages'][0][0]));
        });

        $this->page()->callAction('pdf');
        $this->assertContains('موظف أ', $printed);

        $this->page()->set('withLeave', false)->callAction('pdf');
        $this->assertSame(['موظف د'], $printed);

        $this->page()->set('mode', 'week')->callAction('pdf');
        $this->assertSame(['موظف د'], $printed, 'Several days follow it too.');
    }

    public function test_everyone_is_there_while_the_roster_is_edited(): void
    {
        $this->publishedWithLeaves();

        $this->page()
            ->set('withLeave', false)
            ->callAction('edit')
            ->assertDontSee('إظهار من في إجازة')
            ->assertSee('موظف أ')
            ->assertSee('موظف ج');
    }

    public function test_the_duties_sheet_does_not_offer_it(): void
    {
        $this->publishedWithLeaves();

        $this->page()->set('show', 'duties')->assertDontSee('إظهار من في إجازة');
    }
}
