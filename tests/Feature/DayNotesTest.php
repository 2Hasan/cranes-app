<?php

namespace Tests\Feature;

use App\Filament\Pages\DailySheetPage;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Models\DayNote;
use App\Models\Employee;
use App\Models\Roster;
use App\Models\RosterVersion;
use App\Models\User;
use App\Services\DailySheet;
use App\Services\DayNotes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * The tasks and notes written under people's names on a day of the roster. On the first day «أ» is on day, «هـ» on
 * first night, «د» on last night, «ج» rests and «ب» is on the cycle's day off.
 */
class DayNotesTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    private const TASK = 'نقل المطاط من المرور إلى الفروسية الساعة 1 ظهراً';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    private function page(Roster $roster, ?User $user = null): Testable
    {
        return Livewire::actingAs($user ?? $this->admin)->test(ViewRoster::class, ['record' => $roster->getKey()]);
    }

    /** @param  list<string>  $names */
    private function write(array $names, string $body, int $offset = 0): void
    {
        app(DayNotes::class)->write($this->start()->addDays($offset), array_map(fn (string $name): int => $this->employee($name)->getKey(), $names), $body, $this->admin);
    }

    /** @return array<string, ?string> The note under each name on the published sheet, those off included. */
    private function notes(int $offset = 0): array
    {
        $sheet = app(DailySheet::class)->build($this->start()->addDays($offset));

        return collect([...array_column($sheet['shifts'], 'people'), ...array_column($sheet['shifts'], 'away'), ...array_column($sheet['off'], 'people')])
            ->flatten(1)
            ->pluck('note', 'name')
            ->filter()
            ->all();
    }

    public function test_a_task_given_to_several_people_is_under_each_of_their_names_on_that_day_only(): void
    {
        $this->publishedRosters();

        $this->write(['موظف أ', 'موظف ج'], self::TASK);

        $this->assertEquals(['موظف أ' => self::TASK, 'موظف ج' => self::TASK], $this->notes());
        $this->assertSame([], $this->notes(1));
    }

    public function test_a_new_note_takes_the_place_of_the_old_one(): void
    {
        $this->publishedRosters();
        $this->write(['موظف أ', 'موظف هـ'], 'قديمة');

        $this->write(['موظف أ'], self::TASK);

        $this->assertEquals(['موظف أ' => self::TASK, 'موظف هـ' => 'قديمة'], $this->notes());
    }

    public function test_someone_on_leave_keeps_their_note(): void
    {
        $this->publishedRosters();
        $this->write(['موظف أ'], self::TASK);

        $this->approveLeave($this->employee('موظف أ'), 'annual', 0, 0);

        $this->assertSame(['موظف أ' => self::TASK], $this->notes());
    }

    public function test_the_printed_sheet_has_the_notes_under_the_names(): void
    {
        $this->publishedRosters();
        $this->write(['موظف أ'], self::TASK);
        $this->write(['موظف ج'], 'مراجعة المستودع');

        $html = view('reports.daily-sheet-body', ['sheet' => app(DailySheet::class)->build($this->start()), 'withOff' => true])->render();

        $this->assertStringContainsString(self::TASK, $html);
        $this->assertStringContainsString('مراجعة المستودع', $html);
    }

    public function test_people_tapped_on_an_approved_roster_get_one_task_and_the_roster_does_not_change(): void
    {
        $rosters = $this->publishedRosters();

        $this->page($rosters[0])
            ->call('pickForNote', $this->entry($rosters[0], 'موظف أ')->getKey())
            ->call('pickForNote', $this->entry($rosters[4], 'موظف هـ')->getKey())
            ->call('openNote', 'writeNote')
            ->assertActionMounted('writeNote')
            ->setActionData(['body' => self::TASK])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('notePicks', [])
            ->assertSee(self::TASK);

        $this->assertEquals(['موظف أ' => self::TASK, 'موظف هـ' => self::TASK], $this->notes());
        $this->assertSame(0, RosterVersion::query()->where('status', RosterVersion::STATUS_DRAFT)->count());
    }

    public function test_a_second_tap_takes_someone_out_and_another_day_starts_over(): void
    {
        $rosters = $this->publishedRosters();
        $first = $this->entry($rosters[0], 'موظف أ')->getKey();
        $second = $this->entry($rosters[4], 'موظف هـ')->getKey();
        $nextDay = $this->entry($rosters[0], 'موظف أ', 1)->getKey();

        $this->page($rosters[0])
            ->call('pickForNote', $first)
            ->call('pickForNote', $second)
            ->call('pickForNote', $first)
            ->assertSet('notePicks', [$second])
            ->call('pickForNote', $nextDay)
            ->assertSet('notePicks', [$nextDay]);
    }

    public function test_the_person_picked_while_editing_is_given_a_note_with_others_chosen_by_name(): void
    {
        $rosters = $this->draftRosters();
        $others = [$this->employee('موظف أ')->getKey(), $this->employee('موظف د')->getKey()];

        $this->page($rosters[0])
            ->call('clickCell', $this->entry($rosters[0], 'موظف أ')->getKey())
            ->call('openNote', 'writeNote')
            ->assertSchemaStateSet(['employee_ids' => [$others[0]]])
            ->setActionData(['employee_ids' => $others, 'body' => self::TASK])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertEqualsCanonicalizing($others, DayNote::query()->where('body', self::TASK)->pluck('employee_id')->all());
    }

    public function test_an_existing_note_is_opened_for_change_and_can_be_removed(): void
    {
        $rosters = $this->publishedRosters();
        $this->write(['موظف أ', 'موظف هـ'], self::TASK);

        $this->page($rosters[0])
            ->call('pickForNote', $this->entry($rosters[0], 'موظف أ')->getKey())
            ->call('openNote', 'writeNote')
            ->assertSchemaStateSet(['body' => self::TASK])
            ->call('unmountAction')
            ->call('openNote', 'removeNote')
            ->callMountedAction();

        $this->assertSame(['موظف هـ' => self::TASK], $this->notes());
    }

    public function test_a_note_needs_text_and_someone_to_be_for(): void
    {
        $rosters = $this->publishedRosters();

        $this->page($rosters[0])
            ->callAction('writeNote', ['employee_ids' => [], 'body' => ' '], ['date' => $this->date(), 'employees' => []])
            ->assertHasActionErrors(['employee_ids' => 'required', 'body' => 'required']);
    }

    public function test_only_those_who_manage_the_roster_write_notes(): void
    {
        $rosters = $this->publishedRosters();
        $reader = User::factory()->create(['is_active' => true]);
        $reader->givePermissionTo('employees.view');
        $day = ['date' => $this->date(), 'employees' => []];

        Livewire::actingAs($reader)
            ->test(DailySheetPage::class)
            ->assertActionHidden('note')
            ->call('pickForNote', $this->entry($rosters[0], 'موظف أ')->getKey())
            ->assertSet('notePicks', [])
            ->assertActionHidden('writeNote', $day)
            ->assertActionHidden('removeNote', $day);
    }

    public function test_a_note_is_written_from_the_shared_sheet_for_the_day_on_it(): void
    {
        $this->publishedRosters();
        $employee = Employee::query()->where('full_name', 'موظف أ')->firstOrFail();

        Livewire::actingAs($this->admin)
            ->test(DailySheetPage::class)
            ->set('dayDate', $this->date(1))
            ->assertActionVisible('note')
            ->call('openNote', 'writeNote')
            ->setActionData(['employee_ids' => [$employee->getKey()], 'body' => self::TASK])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSee(self::TASK);

        $this->assertSame(['موظف أ' => self::TASK], $this->notes(1));
    }
}
