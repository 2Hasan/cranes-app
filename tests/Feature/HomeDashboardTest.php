<?php

namespace Tests\Feature;

use App\Enums\CraneStatus;
use App\Enums\EmployeeStatus;
use App\Filament\Pages\HomeDashboard;
use App\Models\CoverAssignment;
use App\Models\Crane;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\ShiftType;
use App\Models\Site;
use App\Models\WorkGroup;
use App\Services\HomeFigures;
use App\Services\LeaveRequests;
use App\Services\RosterApprover;
use App\Services\RosterEditor;
use App\Services\RosterGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

class HomeDashboardTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    private function at(string $time, int $offset = 0): void
    {
        $this->travelTo(CarbonImmutable::parse($this->date($offset).' '.$time));
    }

    /** One part of what the page shows. */
    private function shown(string $part, string $role = 'admin'): mixed
    {
        return Livewire::actingAs($role === 'admin' ? $this->admin : $this->userWithRole($role))
            ->test(HomeDashboard::class)
            ->viewData($part);
    }

    /** @return list<array{string, ?int}> */
    private function waiting(string $role = 'admin'): array
    {
        return array_map(fn (array $row): array => [$row['label'], $row['count']], $this->shown('waiting', $role));
    }

    public function test_the_home_page_groups_the_figures_and_opens_with_the_ones_that_need_a_decision(): void
    {
        // The tire group is hidden here because the test database has no tire site.
        $this->actingAs($this->admin)->get('/admin')->assertOk()
            ->assertSeeInOrder([
                'يحتاج قرارك الآن',
                'الموظفون والنوبات',
                'حالة الرافعات',
            ])
            ->assertDontSee('مخزون المطاط');
    }

    public function test_a_group_is_hidden_from_a_user_who_cannot_see_its_figures(): void
    {
        $this->actingAs($this->userWithRole('technician'))->get('/admin')->assertOk()
            ->assertSee('يحتاج قرارك الآن')
            ->assertSee('حالة الرافعات')
            ->assertDontSee('الموظفون والنوبات')
            ->assertDontSee('في إجازة اليوم');
    }

    public function test_only_what_is_waiting_is_listed_and_an_empty_list_says_so(): void
    {
        $this->at('10:00');

        $this->assertSame([], $this->waiting());
        $this->actingAs($this->admin)->get('/admin')->assertSee('لا يوجد ما ينتظر قرارك.');

        app(LeaveRequests::class)->submit(
            Employee::factory()->create(['status' => EmployeeStatus::Active]),
            LeaveType::query()->where('code', 'casual')->firstOrFail(),
            $this->start()->addDays(3),
            $this->start()->addDays(3),
            null,
            $this->admin,
        );

        $this->assertSame([['طلبات إجازة', 1]], $this->waiting());
    }

    public function test_a_technician_is_not_told_about_decisions_that_are_not_theirs(): void
    {
        $this->at('10:00');
        $this->draftRosters();

        $this->assertSame([], $this->waiting('technician'));
    }

    public function test_changes_waiting_for_approval_count_once_for_the_roster_of_all_the_groups(): void
    {
        $this->at('10:00');
        $this->draftRosters(30);

        $this->assertSame([['جداول نوبات لم تُعتمد', 1]], $this->waiting());
    }

    public function test_the_last_week_of_the_roster_asks_for_the_next_one_until_it_is_made(): void
    {
        $this->publishedRosters(10);

        $this->at('10:00', 1);
        $this->assertSame([], $this->waiting());

        $this->at('10:00', 3);
        $this->assertSame([['الجدول ينتهي في 14/1 ولم يُنشأ الجدول التالي', null]], $this->waiting());

        app(RosterGenerator::class)->generateAll($this->start()->addDays(10), $this->start()->addDays(20), $this->admin);
        $this->assertSame([['جداول نوبات لم تُعتمد', 1]], $this->waiting());
    }

    public function test_groups_without_a_roster_for_today_ask_for_one(): void
    {
        $this->at('10:00');
        $this->fiveGroups();

        $this->assertSame([['لا يوجد جدول نوبات لهذا اليوم', null]], $this->waiting());
    }

    public function test_today_shows_the_shifts_their_groups_and_who_is_away_with_the_type_of_leave(): void
    {
        $this->publishedRosters();
        $this->approveLeave($this->employee('موظف أ'), 'sick', 0, 2);
        $this->at('10:00');

        $today = $this->shown('today');

        $this->assertSame([['نهار', 'أ', 0], ['أول ليل', 'هـ', 1], ['آخر ليل', 'د', 1]], array_map(
            fn (array $shift): array => [$shift['name'], $shift['groups'], $shift['people']],
            $today['shifts'],
        ));
        $this->assertSame([['موظف أ', 'إجازة مرضية', '7/1']], array_map(
            fn (array $row): array => [$row['name'], $row['type'], $row['until']],
            $today['away'],
        ));
        $this->actingAs($this->admin)->get('/admin')->assertSeeInOrder(['في إجازة اليوم', 'موظف أ', 'إجازة مرضية']);
    }

    public function test_the_night_after_midnight_still_belongs_to_the_day_that_began_it(): void
    {
        $this->publishedRosters();

        $this->at('06:30', 1);
        $today = $this->shown('today');
        $this->assertSame([$this->date(), 1410], [$today['date'], $today['elapsed']]);

        $this->at('07:00', 1);
        $today = $this->shown('today');
        $this->assertSame([$this->date(1), 0], [$today['date'], $today['elapsed']]);
    }

    /**
     * The five groups' rosters, approved with a colleague of the first group on each of these extra shifts on the first
     * day.
     *
     * @param  array<string, array{string, string, string}>  $extras  The name, start and end of each, by its code.
     */
    private function publishedWithExtras(array $extras): void
    {
        $group = $this->fiveGroups()[0];

        foreach ($extras as $code => [$name, $starts, $ends]) {
            ShiftType::query()->create(['code' => $code, 'name' => $name, 'starts_at' => $starts, 'ends_at' => $ends, 'color' => 'teal', 'is_active' => true]);
            $this->member($group, "زميل {$name}");
        }

        $rosters = app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays(4), $this->admin)['rosters'];
        $roster = collect($rosters)->firstWhere('work_group_id', $group->getKey());

        foreach ($extras as $code => [$name]) {
            app(RosterEditor::class)->setShift($this->entry($roster, "زميل {$name}"), $this->shift($code), 'مساعدة');
        }

        foreach ($rosters as $each) {
            app(RosterApprover::class)->approve($each->latestVersion(), $this->admin, 'اعتماد');
        }
    }

    /** @return list<string> The shifts the marker of the time now is on. */
    private function marked(): array
    {
        $today = $this->shown('today');

        return array_column(array_filter(
            $today['shifts'],
            fn (array $shift): bool => $shift['from'] <= $today['elapsed'] && $today['elapsed'] < $shift['from'] + $shift['minutes'],
        ), 'name');
    }

    public function test_the_marker_is_on_the_shifts_at_work_when_extra_ones_run_beside_the_day(): void
    {
        $this->publishedWithExtras(['four' => ['4 الى 12', '16:00', '00:00'], 'six' => ['6 الى 2', '18:00', '02:00']]);

        foreach ([
            '10:00' => ['نهار'],
            '16:30' => ['أول ليل', '4 الى 12'],
            '20:00' => ['أول ليل', '4 الى 12', '6 الى 2'],
            '23:30' => ['4 الى 12', '6 الى 2', 'آخر ليل'],
        ] as $time => $names) {
            $this->at($time);
            $this->assertSame($names, $this->marked(), $time);
        }

        $this->at('01:00', 1);
        $this->assertSame(['6 الى 2', 'آخر ليل'], $this->marked());

        $this->at('05:48', 1);
        $this->assertSame(['آخر ليل'], $this->marked());
        // 22 hours and 48 minutes of 24.
        $this->actingAs($this->admin)->get('/admin')->assertSee('style="inset-inline-start: 95%"', escape: false);
    }

    public function test_shifts_at_the_same_time_are_one_under_the_other(): void
    {
        $this->publishedWithExtras(['four' => ['4 الى 12', '16:00', '00:00'], 'six' => ['6 الى 2', '18:00', '02:00']]);
        $this->at('10:00');

        $this->assertSame(
            ['نهار' => 0, 'أول ليل' => 0, '4 الى 12' => 1, '6 الى 2' => 2, 'آخر ليل' => 0],
            array_column($this->shown('today')['shifts'], 'lane', 'name'),
        );
    }

    public function test_an_extra_shift_that_begins_before_the_day_does_not_begin_it(): void
    {
        $this->publishedWithExtras(['early' => ['6 الى 2', '06:00', '14:00']]);

        $this->at('06:30', 1);
        $this->assertSame($this->date(), $this->shown('today')['date']);
        $this->assertSame(['آخر ليل'], $this->marked());

        $this->at('07:30');
        $today = $this->shown('today');
        $this->assertSame([$this->date(), 90, 1500], [$today['date'], $today['elapsed'], $today['minutes']]);
        $this->assertSame(['6 الى 2', 'نهار'], $this->marked());
    }

    public function test_after_midnight_the_leaves_are_those_of_the_new_day(): void
    {
        $this->publishedRosters();
        $this->approveLeave($this->employee('موظف أ'), 'annual', 1, 1);
        $this->approveLeave($this->employee('موظف ب'), 'annual', 2, 2);

        $this->travelTo(CarbonImmutable::parse($this->date(2).' 02:00'));

        $this->assertSame(['موظف ب'], array_column(app(HomeFigures::class)->today()['away'], 'name'));
    }

    public function test_the_cranes_are_counted_by_status_for_those_who_can_see_them(): void
    {
        $site = Site::factory()->create();
        Crane::factory()->create(['site_id' => $site->getKey(), 'status' => CraneStatus::UnderMaintenance]);
        Crane::factory()->count(2)->create(['site_id' => $site->getKey(), 'status' => CraneStatus::Working]);

        $cranes = $this->shown('cranes');

        $this->assertSame([3, 2, 1, 0], [$cranes['total'], $cranes['working'], $cranes['maintenance'], $cranes['stopped']]);
        $this->assertNull($this->shown('cranes', 'employee'));
    }

    public function test_the_overtime_figure_counts_days_not_hours(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
        $group = WorkGroup::factory()->create();
        $employee = Employee::factory()->day()->create(['status' => EmployeeStatus::Active]);

        foreach (['2027-01-05', '2027-01-05', '2027-01-12'] as $date) {
            CoverAssignment::query()->create([
                'employee_id' => $employee->getKey(),
                'work_group_id' => $group->getKey(),
                'shift_type_id' => $this->shift('day')->getKey(),
                'work_date' => $date,
                'hours' => 8,
                'reason' => 'تغطية',
                'status' => CoverAssignment::STATUS_APPROVED,
            ]);
        }

        $this->assertSame(2, $this->shown('people')['overtime_days']);
        $this->actingAs($this->admin)->get('/admin')
            ->assertSee('أيام العمل الإضافي هذا الشهر')
            ->assertDontSee('ساعات العمل الإضافي');
    }
}
