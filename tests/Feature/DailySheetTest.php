<?php

namespace Tests\Feature;

use App\Filament\Pages\DailySheetPage;
use App\Models\CallSign;
use App\Models\Employee;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Services\CoverService;
use App\Services\DailySheet;
use App\Services\RosterEditor;
use App\Services\RosterGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * The day's sheet of all the groups together. On the first day «أ» is on day, «هـ» on first night, «د» on last night,
 * «ج» rests and «ب» is on the cycle's day off.
 */
class DailySheetTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    private function sign(string $code, int $order): CallSign
    {
        return CallSign::query()->create(['code' => $code, 'sort_order' => $order, 'is_active' => true]);
    }

    /** @return array<string, mixed> The published sheet of a day. */
    private function sheet(int $offset = 0): array
    {
        return app(DailySheet::class)->build($this->start()->addDays($offset));
    }

    /** @return array<string, mixed> */
    private function shiftOf(array $sheet, string $code): array
    {
        return collect($sheet['shifts'])->firstWhere('code', $code);
    }

    /** @return array<string, list<string>> The names under each reason for being off. */
    private function off(array $sheet): array
    {
        return collect($sheet['off'])->mapWithKeys(fn (array $column): array => [$column['label'] => array_column($column['people'], 'name')])->all();
    }

    /** The first group with three people on the day shift, whose signs run against the order of their names. */
    private function threeOnDays(): Roster
    {
        $group = $this->group('أ');
        $this->member($group, 'باسم');
        $this->member($group, 'تركي');
        $roster = $this->generate($group);

        foreach (['موظف أ' => $this->sign('س1', 1), 'تركي' => $this->sign('ش3', 3), 'باسم' => $this->sign('س5', 5)] as $name => $sign) {
            $this->entry($roster, $name)->update(['call_sign_id' => $sign->getKey()]);
        }

        return $roster;
    }

    public function test_one_sheet_holds_every_group_with_its_letter_over_its_shift(): void
    {
        $this->publishedRosters();

        $sheet = $this->sheet();

        $this->assertSame('الثلاثاء', $sheet['weekday']);
        $this->assertSame('5/1/2027', $sheet['date_label']);
        $this->assertSame(['نهار' => 'أ', 'أول ليل' => 'هـ', 'آخر ليل' => 'د'], array_column($sheet['shifts'], 'groups', 'name'));
        $this->assertSame(['راحة' => ['موظف ج'], 'إجازة شفت' => ['موظف ب']], $this->off($sheet));
    }

    public function test_the_letter_of_the_group_is_beside_each_name_and_not_over_the_shift(): void
    {
        $this->publishedRosters();

        $html = view('reports.daily-sheet-body', ['sheet' => $this->sheet()])->render();
        $board = Livewire::actingAs($this->admin)->test(DailySheetPage::class)->set('dayDate', $this->date())->callAction('edit')->html();
        $board = preg_replace('~<!--.*?-->~s', '', $board);

        foreach (['أ' => 'نهار', 'هـ' => 'أول ليل', 'د' => 'آخر ليل'] as $letter => $shift) {
            $this->assertMatchesRegularExpression('~<th class="name" colspan="3"[^>]*>نوبة '.$shift.'</th>~u', $html);
            $this->assertMatchesRegularExpression('~>موظف '.$letter.'\s*</td>\s*<td class="letter"[^>]*>'.$letter.'</td>~u', $html);
            $this->assertMatchesRegularExpression('~ui-person-name">موظف '.$letter.'</span>\s*<span class="ui-person-group"[^>]*>'.$letter.'</span>~u', $board);
        }

        $this->assertDoesNotMatchRegularExpression('~<div class="ui-column-head">(?:(?!</div>).)*ui-column-group~su', $board);
        $this->assertDoesNotMatchRegularExpression('~ui-person-name">موظف ج</span>\s*<span class="ui-person-group"~u', $board, 'The box of a group off has its letter already.');
    }

    public function test_someone_on_leave_or_covering_has_the_letter_of_their_own_group(): void
    {
        $this->publishedRosters();
        $group = $this->group('و');
        $this->approveLeave($this->employee('موظف و'), 'annual', 0, 0);
        $covers = app(CoverService::class);
        $covers->approve($covers->request($this->employee('موظف ج'), $this->employee('موظف أ')->groupOn($this->start()), $this->shift('day'), $this->start(), 'نقص', $this->admin), $this->admin);

        $sheet = $this->sheet();
        $letters = collect($sheet['shifts'])->flatMap(fn (array $shift): array => [...$shift['people'], ...$shift['away']])->pluck('group', 'name');

        $this->assertSame('و', $letters['موظف و']);
        $this->assertSame('ج', $letters['موظف ج']);
        $this->assertSame('أ', $this->shiftOf($sheet, 'day')['groups'], $group->name);
    }

    public function test_each_group_off_has_a_box_of_its_own(): void
    {
        $this->fiveGroups();
        $this->group('و', 2);
        app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin);

        $off = app(DailySheet::class)->build($this->start(), editing: true)['off'];

        $this->assertSame(
            [['راحة', 'ج', ['موظف ج']], ['راحة', 'و', ['موظف و']], ['إجازة شفت', 'ب', ['موظف ب']]],
            array_map(fn (array $box): array => [$box['label'], $box['groups'], array_column($box['people'], 'name')], $off),
        );
    }

    public function test_a_reason_with_nobody_keeps_one_empty_box(): void
    {
        $this->generate($this->group('أ'));

        $off = app(DailySheet::class)->build($this->start(), editing: true)['off'];

        $this->assertSame([['راحة', '', []], ['إجازة شفت', '', []]], array_map(fn (array $box): array => array_values($box), $off));
    }

    public function test_people_are_listed_in_the_order_of_their_call_signs(): void
    {
        $this->threeOnDays();

        $day = $this->shiftOf(app(DailySheet::class)->build($this->start(), editing: true), 'day');

        $this->assertSame(['موظف أ' => 'س 1', 'تركي' => 'ش 3', 'باسم' => 'س 5'], array_column($day['people'], 'code', 'name'));
    }

    public function test_someone_on_leave_is_under_their_shift_with_the_type_of_leave(): void
    {
        $this->publishedRosters();
        $this->approveLeave($this->employee('موظف هـ'), 'sick', 0, 0);

        $sheet = $this->sheet();
        $night = $this->shiftOf($sheet, 'first_night');

        $this->assertSame([], $night['people']);
        $this->assertSame(['موظف هـ' => 'إجازة مرضية'], array_column($night['away'], 'code', 'name'));
        $this->assertSame('هـ', $night['groups']);
    }

    public function test_a_leave_on_a_day_of_rest_is_on_the_sheet_and_not_under_rest(): void
    {
        $this->publishedRosters();
        $this->approveLeave($this->employee('موظف أ'), 'sick', 0, 0);
        $this->approveLeave($this->employee('موظف ج'), 'annual', 0, 0);

        $sheet = $this->sheet();

        $this->assertSame([], $this->off($sheet)['راحة']);
        $this->assertSame(['موظف ج' => 'إجازة سنوية'], array_column($this->shiftOf($sheet, 'first_night')['away'], 'code', 'name'));
    }

    public function test_someone_absent_is_under_the_shift_they_missed(): void
    {
        $roster = $this->publishedRosters()[0];
        $this->entry($roster, 'موظف أ')->update(['status' => RosterEntry::STATUS_ABSENT]);

        $this->assertSame(['موظف أ' => 'غياب'], array_column($this->shiftOf($this->sheet(), 'day')['away'], 'code', 'name'));
    }

    public function test_shift_staff_on_leave_without_a_roster_are_listed_and_day_staff_are_not(): void
    {
        $this->publishedRosters();
        $this->approveLeave(Employee::factory()->create(['full_name' => 'بلا مجموعة']), 'annual', 0, 0);
        $this->approveLeave(Employee::factory()->day()->create(['full_name' => 'موظف إداري']), 'annual', 0, 0);

        $away = array_merge(...array_column($this->sheet()['shifts'], 'away'));

        $this->assertSame(['بلا مجموعة'], array_column($away, 'name'));
    }

    public function test_one_person_from_another_group_does_not_add_their_letter_to_the_shift(): void
    {
        $groups = $this->fiveGroups();
        $this->member($groups[0], 'زميل أ');
        $this->member($groups[0], 'ثالث أ');
        $rosters = app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin)['rosters'];
        app(RosterEditor::class)->setShift($this->entry($rosters[2], 'موظف ج'), $this->shift('day'), 'مساعدة');

        $day = $this->shiftOf(app(DailySheet::class)->build($this->start(), editing: true), 'day');

        $this->assertCount(4, $day['people']);
        $this->assertSame('أ', $day['groups']);
    }

    public function test_the_sheet_leaves_a_blank_line_then_those_on_leave_as_the_printed_one_does(): void
    {
        $roster = $this->threeOnDays();
        $onLeave = $this->member($roster->group, 'سيف');
        app(RosterGenerator::class)->addMissing($roster->latestVersion());
        $this->approveLeave($onLeave, 'annual', 0, 0);

        $lines = app(DailySheet::class)->build($this->start(), editing: true)['lines'];

        $this->assertSame(['موظف أ', 'تركي', 'باسم', null, 'سيف', null], array_map(fn (array $line): ?string => $line[0]['name'] ?? null, $lines));
        $this->assertSame('إجازة سنوية', $lines[4][0]['code']);
    }

    public function test_the_shared_sheet_shows_those_off_only_when_asked(): void
    {
        $this->publishedRosters();
        $sheet = $this->sheet();

        $plain = view('reports.daily-sheet-body', ['sheet' => $sheet, 'withOff' => false])->render();
        $full = view('reports.daily-sheet-body', ['sheet' => $sheet, 'withOff' => true])->render();

        $this->assertStringContainsString('موظف أ', $plain);
        $this->assertStringNotContainsString('موظف ج', $plain);
        $this->assertStringContainsString('موظف ج', $full);
    }

    public function test_a_week_is_seven_sheets(): void
    {
        $this->publishedRosters(days: 7);

        $week = app(DailySheet::class)->between($this->start(), $this->start()->addDays(6));

        $this->assertSame([$this->date(), $this->date(6)], [$week[0]['date'], $week[6]['date']]);
        $this->assertSame('ب', $this->shiftOf($week[1], 'day')['groups']);
    }
}
