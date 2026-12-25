<?php

namespace Tests\Feature;

use App\Enums\CraneStatus;
use App\Enums\EmployeeStatus;
use App\Filament\Pages\HomeDashboard;
use App\Models\CoverAssignment;
use App\Models\Crane;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Site;
use App\Models\WorkGroup;
use App\Services\HomeFigures;
use App\Services\LeaveRequests;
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
