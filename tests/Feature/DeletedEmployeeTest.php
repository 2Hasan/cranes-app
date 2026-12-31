<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Filament\Resources\DayStaff\Pages\ManageDayStaff;
use App\Filament\Resources\Employees\Pages\ManageEmployees;
use App\Filament\Resources\PointClaims\Pages\ManagePointClaims;
use App\Filament\Resources\Rosters\Pages\ManageRosters;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PointClaim;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Models\RewardRule;
use App\Models\Roster;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\EmployeeImporter;
use App\Services\EmployeeService;
use App\Services\GroupMembership;
use App\Services\GroupRotation;
use App\Services\PointsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/** What a deleted employee leaves behind: new rosters do without them, and adding their number again brings them back. */
class DeletedEmployeeTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    private WorkGroup $first;

    private WorkGroup $second;

    /** Two groups with a member each, ten days after they started. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
        $this->travelTo($this->start()->setTime(9, 0));
        $this->first = $this->group('أ');
        $this->second = $this->group('ب');
        $this->travelTo($this->start()->addDays(10)->setTime(9, 0));
    }

    /** Someone in the first group since the start, deleted today. */
    private function deleted(): Employee
    {
        $employee = $this->member($this->first, 'سالم ناصر');
        $employee->update(['employee_number' => '90002', 'phone' => '0501234567']);
        app(EmployeeService::class)->delete($employee, 'خطأ في الإدخال');

        return $employee;
    }

    /** A reward that one point is enough for. */
    private function reward(): RewardRule
    {
        return RewardRule::query()->create([
            'name' => 'مكافأة', 'points_required' => 1, 'reward_type' => RewardRule::TYPE_VALUE, 'reward_value' => 10, 'is_active' => true,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function add(array $data = []): Testable
    {
        return Livewire::actingAs($this->admin)
            ->test(ManageEmployees::class)
            ->callAction('create', ['employee_number' => '90002', 'full_name' => 'سالم خالد ناصر', ...$data]);
    }

    /** @return list<string> The names on a group's newest roster. */
    private function namesOn(WorkGroup $group): array
    {
        return Roster::query()->where('work_group_id', $group->getKey())->latest('id')->firstOrFail()->latestVersion()
            ->entries()->with('employee')->get()
            ->pluck('employee.full_name')->unique()->sort()->values()->all();
    }

    public function test_a_roster_is_made_on_the_day_a_member_was_deleted(): void
    {
        $this->deleted();

        Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->callAction('generate', ['period_start' => $this->date(10), 'period_end' => $this->date(14)])
            ->assertHasNoActionErrors();

        $this->assertSame(['موظف أ'], $this->namesOn($this->first));
    }

    public function test_the_roster_window_counts_neither_a_deleted_member_nor_a_group_left_with_nobody(): void
    {
        $this->deleted();
        app(EmployeeService::class)->delete($this->employee('موظف ب'), 'انتهاء العمل');

        $this->assertSame(['المجموعة أ'], app(GroupRotation::class)->groups()->pluck('name')->all());
        Livewire::actingAs($this->admin)
            ->test(ManageRosters::class)
            ->mountAction('generate')
            ->assertMountedActionModalSee('المجموعات: 1، الموظفون: 1.');
    }

    public function test_deleting_someone_ends_their_placement_today_and_cancels_the_one_to_come(): void
    {
        $employee = $this->member($this->first, 'سالم ناصر');
        $employee->groupAssignments()->update(['ends_on' => $this->date(12)]);
        app(GroupMembership::class)->assign($employee, $this->second, $this->start()->addDays(13));

        app(EmployeeService::class)->delete($employee, 'انتهاء العمل');

        $placement = $employee->groupAssignments()->sole();
        $this->assertTrue($placement->group->is($this->first));
        $this->assertSame($this->date(10), $placement->ends_on->toDateString());
        $this->assertSame(
            ['المجموعة ب من 2027-01-18'],
            AuditLog::query()->where('action', 'employee.delete')->sole()->after['cancelled_placements'],
        );
    }

    public function test_adding_the_number_of_a_deleted_employee_brings_back_their_own_record(): void
    {
        $employee = $this->deleted();

        $this->add()->assertHasNoActionErrors()->assertNotified('عاد الموظف بسجله السابق');

        $back = Employee::query()->where('employee_number', '90002')->sole();
        $this->assertTrue($back->is($employee));
        $this->assertSame('سالم خالد ناصر', $back->full_name);
        $this->assertSame('0501234567', $back->phone);
        $this->assertSame(
            ['full_name' => 'سالم خالد ناصر'],
            AuditLog::query()->where('action', 'employee.restore')->sole()->after,
        );
    }

    public function test_the_window_says_whose_number_it_is_before_saving(): void
    {
        $this->deleted();

        Livewire::actingAs($this->admin)
            ->test(ManageEmployees::class)
            ->mountAction('create')
            ->assertMountedActionModalDontSee('رقم موظف محذوف')
            ->fillForm(['employee_number' => '90002'])
            ->assertMountedActionModalSee('هذا رقم موظف محذوف: سالم ناصر');
    }

    public function test_someone_back_on_the_day_they_were_deleted_carries_on_in_their_group(): void
    {
        $employee = $this->deleted();

        $this->add(['group_id' => $this->first->getKey(), 'group_starts_on' => $this->date(10)])->assertHasNoActionErrors();

        $placement = $employee->groupAssignments()->sole();
        $this->assertSame($this->date(), $placement->starts_on->toDateString());
        $this->assertNull($placement->ends_on);
    }

    public function test_someone_can_come_back_to_another_group(): void
    {
        $employee = $this->deleted();

        $this->add(['group_id' => $this->second->getKey(), 'group_starts_on' => $this->date(10)])->assertHasNoActionErrors();

        $this->assertSame('المجموعة أ', $employee->groupOn($this->start()->addDays(9))->name);
        $this->assertSame('المجموعة ب', $employee->groupOn($this->start()->addDays(10))->name);
        $this->assertNull($employee->groupAssignments()->latest('id')->first()->ends_on);
    }

    public function test_a_group_that_cannot_be_given_keeps_the_window_open_with_the_reason(): void
    {
        $this->deleted();

        $this->add(['group_id' => $this->first->getKey(), 'group_starts_on' => $this->date(-3)])
            ->assertNotified('لم يُضف الموظف')
            ->assertActionMounted('create');

        $this->assertNull(Employee::query()->where('employee_number', '90002')->first());
    }

    public function test_the_number_of_someone_still_there_is_refused_and_a_new_one_is_added_as_before(): void
    {
        $employee = $this->member($this->first, 'سعد');
        $employee->update(['employee_number' => '90002']);

        $this->add()->assertHasActionErrors(['employee_number']);
        $this->add(['employee_number' => '90003'])->assertHasNoActionErrors()->assertNotNotified('عاد الموظف بسجله السابق');

        $this->assertSame('سعد', $employee->fresh()->full_name);
        $this->assertTrue(AuditLog::query()->where('action', 'employee.create')->exists());
    }

    public function test_an_employee_can_be_changed_to_the_number_of_a_deleted_one(): void
    {
        $deleted = $this->deleted();
        $employee = $this->employee('موظف أ');

        Livewire::actingAs($this->admin)
            ->test(ManageEmployees::class)
            ->mountTableAction('edit', $employee)
            ->setTableActionData(['employee_number' => '90002'])
            ->assertMountedActionModalSee('هذا رقم موظف محذوف: سالم ناصر. عند الحفظ ينتقل الرقم إلى هذا الموظف')
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertSame('90002', $employee->fresh()->employee_number);
        $this->assertTrue($deleted->fresh()->trashed());
        $this->assertSame("90002 محذوف {$deleted->getKey()}", $deleted->fresh()->employee_number);
        $this->assertSame(
            ['رقمه أُعطي لموظف آخر'],
            AuditLog::query()->where('action', 'employee.update')->where('subject_id', $deleted->getKey())->pluck('reason')->all(),
        );
    }

    public function test_a_number_can_change_hands_again_after_its_new_owner_is_deleted(): void
    {
        $this->deleted();
        $service = app(EmployeeService::class);
        $second = $service->save(['employee_number' => '90002'], $this->employee('موظف أ'));
        $service->delete($second, 'انتهاء العمل');

        $service->save(['employee_number' => '90002'], $this->employee('موظف ب'));

        $this->assertSame('90002', $this->employee('موظف ب')->employee_number);
        $this->assertCount(2, Employee::onlyTrashed()->where('employee_number', 'like', '90002 محذوف %')->get());
    }

    public function test_the_number_of_someone_still_there_cannot_be_taken_by_a_change(): void
    {
        $this->employee('موظف ب')->update(['employee_number' => '90003']);

        Livewire::actingAs($this->admin)
            ->test(ManageEmployees::class)
            ->callTableAction('edit', $this->employee('موظف أ'), ['employee_number' => '90003'])
            ->assertHasTableActionErrors(['employee_number']);
    }

    public function test_the_fixed_day_page_brings_back_a_deleted_employee_too(): void
    {
        $employee = $this->deleted();

        Livewire::actingAs($this->admin)
            ->test(ManageDayStaff::class)
            ->callAction('create', [
                'employee_number' => '90002',
                'full_name' => 'سالم ناصر',
                'status' => EmployeeStatus::Active,
                'starts_at' => '07:00',
                'ends_at' => '15:00',
                'working_weekdays' => [0, 1],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('عاد الموظف بسجله السابق');

        $back = Employee::query()->where('employee_number', '90002')->sole();
        $this->assertTrue($back->is($employee));
        $this->assertSame(WorkType::Day, $back->work_type);
        $this->assertSame([0, 1], $back->daySchedule->working_weekdays);
    }

    public function test_a_spreadsheet_brings_back_a_deleted_employee_and_its_preview_names_them(): void
    {
        $employee = $this->deleted();
        $path = tempnam(sys_get_temp_dir(), 'employees').'.csv';
        file_put_contents($path, "الرقم الوظيفي,الاسم الكامل,المجموعة\n90002,سالم ناصر,المجموعة أ\n90003,خالد,المجموعة أ\n");

        $preview = app(EmployeeImporter::class)->preview($path);
        app(EmployeeImporter::class)->import($preview['rows']);

        $this->assertSame(['سالم ناصر'], $preview['returning']);
        $this->assertTrue(Employee::query()->where('employee_number', '90002')->sole()->is($employee));
        $this->assertSame('المجموعة أ', $employee->groupOn(now())->name);
    }

    public function test_the_account_of_a_deleted_employee_can_be_given_to_another(): void
    {
        $account = User::factory()->create(['is_active' => true]);
        $deleted = $this->deleted();
        $deleted->update(['user_id' => $account->getKey()]);

        $this->add(['employee_number' => '90003', 'user_id' => $account->getKey()])->assertHasNoActionErrors();

        $this->assertSame('90003', $account->employee->employee_number);
        $this->assertNull($deleted->fresh()->user_id);
    }

    public function test_the_points_of_a_deleted_employee_can_still_be_approved_and_taken_back(): void
    {
        $task = PointsTask::query()->firstOrFail();
        $task->update(['points' => 5, 'approves_automatically' => false]);
        $this->reward();
        $points = app(PointsService::class);
        $employee = $this->member($this->first, 'سالم ناصر');
        $entry = $points->earn($employee, $task, $this->start(), 'deleted:e1', by: $this->admin);
        app(EmployeeService::class)->delete($employee, 'انتهاء العمل');

        $points->approve($entry->fresh(), $this->admin);

        $this->assertSame(PointsLedgerEntry::STATUS_APPROVED, $entry->fresh()->status);
        $this->assertFalse(PointClaim::query()->exists());

        $points->reverseEarn('deleted:e1', $this->admin, 'حذف العملية');

        $this->assertSame(0, $points->balance($employee));
    }

    public function test_the_reward_of_a_deleted_employee_is_still_named(): void
    {
        $claim = PointClaim::query()->create([
            'employee_id' => $this->deleted()->getKey(),
            'reward_rule_id' => $this->reward()->getKey(),
            'status' => PointClaim::STATUS_REQUESTED,
            'points_snapshot' => 1,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ManagePointClaims::class)
            ->assertSee('سالم ناصر')
            ->mountTableAction('approve', $claim)
            ->assertMountedActionModalSee('سالم ناصر، يُخصم من النقاط: 1.');
    }
}
