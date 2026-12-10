<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Filament\Pages\EmployeeReportPage;
use App\Filament\Pages\HrReportPage;
use App\Filament\Resources\Employees\Pages\ManageEmployees;
use App\Filament\Resources\PointClaims\Pages\ManagePointClaims;
use App\Filament\Resources\PointsEntries\Pages\ManagePointsEntries;
use App\Filament\Resources\WorkGroups\Pages\ManageWorkGroups;
use App\Models\Employee;
use App\Models\PointClaim;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Models\RewardRule;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\PointsService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminActionsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    public function test_the_shift_staff_list_leaves_out_day_staff(): void
    {
        $shift = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
        $day = Employee::factory()->day()->create(['status' => EmployeeStatus::Active]);

        Livewire::actingAs($this->admin)
            ->test(ManageEmployees::class)
            ->assertCanSeeTableRecords([$shift])
            ->assertCanNotSeeTableRecords([$day]);
    }

    public function test_the_members_action_adds_shift_staff_who_are_not_in_a_group(): void
    {
        $group = WorkGroup::factory()->create();
        $free = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);

        Livewire::actingAs($this->admin)
            ->test(ManageWorkGroups::class)
            ->callTableAction('members', $group, ['employee_ids' => [$free->getKey()], 'starts_on' => now()->toDateString()])
            ->assertHasNoTableActionErrors();

        $this->assertSame($group->getKey(), $free->fresh()->groupOn(now())?->getKey());
    }

    public function test_deleting_a_points_entry_reverses_it(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        $task = PointsTask::query()->where('source', 'tire_return')->firstOrFail();
        $task->update(['points' => 2]);

        $points = app(PointsService::class);
        $entry = $points->earn($employee, $task, now()->toImmutable(), 'ui:delete:e1', by: $this->admin);
        $points->approve($entry, $this->admin);

        $this->assertSame(2, $points->balance($employee));

        Livewire::actingAs($this->admin)
            ->test(ManagePointsEntries::class)
            ->callTableAction('deleteEntry', $entry, ['reason' => 'خطأ في الإدخال'])
            ->assertHasNoTableActionErrors();

        $this->assertSame(0, $points->balance($employee));
    }

    public function test_the_claims_refresh_action_opens_claims_for_existing_points(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);

        RewardRule::query()->create([
            'name' => '2 نقطة = يوم إجازة',
            'points_required' => 2,
            'reward_type' => RewardRule::TYPE_LEAVE_DAYS,
            'reward_days' => 1,
            'is_active' => true,
        ]);

        PointsLedgerEntry::query()->create([
            'employee_id' => $employee->getKey(),
            'kind' => PointsLedgerEntry::KIND_EARN,
            'points' => 5,
            'idempotency_key' => 'ui:refresh:e1',
            'operation_date' => now()->toDateString(),
            'status' => PointsLedgerEntry::STATUS_APPROVED,
            'created_at' => now(),
        ]);

        Livewire::actingAs($this->admin)
            ->test(ManagePointClaims::class)
            ->callAction('refreshEligibility');

        $this->assertTrue(
            PointClaim::query()
                ->where('employee_id', $employee->getKey())
                ->where('status', PointClaim::STATUS_ELIGIBLE)
                ->exists(),
        );
    }

    public function test_the_hr_report_pdf_action_downloads_a_pdf(): void
    {
        Livewire::actingAs($this->admin)
            ->test(HrReportPage::class)
            ->callAction('pdf')
            ->assertHasNoActionErrors();
    }

    public function test_the_employee_report_pdf_action_runs_for_a_chosen_employee(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);

        Livewire::actingAs($this->admin)
            ->test(EmployeeReportPage::class)
            ->set('data.employee_id', $employee->getKey())
            ->callAction('pdf')
            ->assertHasNoActionErrors()
            ->assertFileDownloaded('employee-report-'.$employee->employee_number.'-'.now()->format('Y-m').'.pdf');
    }

    public function test_reversing_points_withdraws_the_claim_they_no_longer_cover(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);

        RewardRule::query()->create([
            'name' => '2 نقطة = يوم إجازة',
            'points_required' => 2,
            'reward_type' => RewardRule::TYPE_LEAVE_DAYS,
            'reward_days' => 1,
            'is_active' => true,
        ]);

        $task = PointsTask::query()->where('source', 'tire_return')->firstOrFail();
        $task->update(['points' => 2]);

        $points = app(PointsService::class);
        $entry = $points->earn($employee, $task, now()->toImmutable(), 'ui:withdraw:e1', by: $this->admin);
        $points->approve($entry, $this->admin);

        $claim = PointClaim::query()->where('employee_id', $employee->getKey())->firstOrFail();
        $this->assertSame(PointClaim::STATUS_ELIGIBLE, $claim->status);

        $points->reverseEarn('ui:withdraw:e1', $this->admin, 'خطأ في الإدخال');

        $this->assertSame(PointClaim::STATUS_REJECTED, $claim->fresh()->status);

        Livewire::actingAs($this->admin)
            ->test(ManagePointsEntries::class)
            ->assertTableActionHidden('deleteEntry', $entry);
    }
}
