<?php

namespace Tests\Feature;

use App\Filament\Pages\DailySheetPage;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Models\Employee;
use App\Models\Roster;
use App\Models\ShiftType;
use App\Services\DailySheet;
use App\Services\RosterApprover;
use App\Services\RosterEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * The shared sheet leaves out an added shift, like four to twelve, on a day nobody is on it. The three shifts of the
 * day are always there, and so is every shift where the roster is edited.
 */
class EmptyExtraShiftsTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    private const MAIN = ['نهار', 'أول ليل', 'آخر ليل'];

    private const ALL = ['6 الى 2', 'نهار', 'أول ليل', '4 الى 12', 'آخر ليل'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();

        foreach (['four' => ['4 الى 12', '16:00', '00:00'], 'six' => ['6 الى 2', '06:00', '14:00']] as $code => [$name, $starts, $ends]) {
            ShiftType::query()->create(['code' => $code, 'name' => $name, 'starts_at' => $starts, 'ends_at' => $ends, 'color' => 'teal', 'is_active' => true]);
        }
    }

    /** The first group's roster, approved after «زميل أ» was put on the four to twelve shift of the first day. */
    private function publishedWithOneOnFour(): Roster
    {
        $group = $this->group('أ');
        $this->member($group, 'زميل أ');
        $roster = $this->generate($group);
        app(RosterEditor::class)->setShift($this->entry($roster, 'زميل أ'), $this->shift('four'), 'مساعدة');
        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin, 'اعتماد');

        return $roster;
    }

    /** @return list<string> */
    private function shiftsOn(int $offset, bool $editing = false): array
    {
        return array_column(app(DailySheet::class)->build($this->start()->addDays($offset), $editing)['shifts'], 'name');
    }

    public function test_an_added_shift_is_on_the_shared_sheet_only_on_the_days_someone_is_on_it(): void
    {
        $this->publishedWithOneOnFour();

        $this->assertSame(['نهار', 'أول ليل', '4 الى 12', 'آخر ليل'], $this->shiftsOn(0));
        $this->assertSame(self::MAIN, $this->shiftsOn(1));

        Livewire::actingAs($this->admin)
            ->test(DailySheetPage::class)
            ->set('dayDate', $this->date(1))
            ->assertSee('نوبة نهار')
            ->assertDontSee('نوبة 4 الى 12')
            ->assertDontSee('نوبة 6 الى 2')
            ->set('dayDate', $this->date())
            ->assertSee('نوبة 4 الى 12')
            ->assertDontSee('نوبة 6 الى 2');
    }

    public function test_every_shift_is_there_to_move_someone_to_while_the_roster_is_edited(): void
    {
        $roster = $this->publishedWithOneOnFour();

        $this->assertSame(self::ALL, $this->shiftsOn(1, editing: true));

        $page = Livewire::actingAs($this->admin)->test(ViewRoster::class, ['record' => $roster->getKey()])->set('dayDate', $this->date(1));
        $this->assertSame(self::ALL, array_column($page->instance()->sheets()[0]['shifts'], 'name'));
    }

    public function test_an_added_shift_stays_when_the_only_one_on_it_is_on_leave(): void
    {
        $this->publishedWithOneOnFour();
        $this->approveLeave($this->employee('زميل أ'), 'sick', 0, 0);

        $this->assertContains('4 الى 12', $this->shiftsOn(0));
    }

    public function test_someone_on_leave_with_no_shift_is_never_left_out_with_an_empty_one(): void
    {
        $this->publishedRosters();

        foreach (['أحمد', 'باسم', 'تركي', 'ثامر'] as $name) {
            $this->approveLeave(Employee::factory()->create(['full_name' => $name]), 'annual', 0, 0);
        }

        $sheet = app(DailySheet::class)->build($this->start());

        $this->assertSame(self::MAIN, array_column($sheet['shifts'], 'name'));
        $this->assertEqualsCanonicalizing(
            ['أحمد', 'باسم', 'تركي', 'ثامر'],
            array_column(array_merge(...array_column($sheet['shifts'], 'away')), 'name'),
        );
        $this->assertCount(3, $sheet['lines'][0]);
    }

    public function test_the_added_shifts_stay_when_they_are_the_only_ones_in_use(): void
    {
        ShiftType::query()->whereIn('name', self::MAIN)->update(['is_active' => false]);
        $this->approveLeave(Employee::factory()->create(['full_name' => 'أحمد']), 'annual', 0, 0);

        $this->assertSame(['6 الى 2', '4 الى 12'], $this->shiftsOn(0));
    }
}
