<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\DayStaff\Pages\ManageDayStaff;
use App\Filament\Resources\Employees\Pages\ManageEmployees;
use App\Filament\Resources\LeaveBalances\Pages\ManageLeaveBalances;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\LeaveLedger;
use App\Services\LeaveStatement;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LeaveStatementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2027-03-10 09:00'));

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        $this->employee = Employee::factory()->create(['status' => EmployeeStatus::Active, 'full_name' => 'سالم الدوسري']);

        $this->entry($this->employee, 'annual', LeaveLedgerEntry::KIND_ACCRUAL, 30, 'استحقاق سنة 2027');
        $this->entry($this->employee, 'annual', LeaveLedgerEntry::KIND_DEDUCTION, -5, 'اعتماد إجازة');
        $this->entry($this->employee, 'annual', LeaveLedgerEntry::KIND_REVERSAL, 2, 'إلغاء إجازة');
        $this->entry($this->employee, 'extra', LeaveLedgerEntry::KIND_REWARD_CREDIT, 1, 'مكافأة نقاط: يوم إجازة');
    }

    public function test_the_balances_add_up_to_what_is_left(): void
    {
        $balances = collect($this->statement()['balances'])->keyBy('type');

        $this->assertSame(['type' => 'سنوية', 'added' => 30, 'deducted' => 3, 'remaining' => 27], $balances['سنوية']);
        $this->assertSame(['type' => 'إضافية', 'added' => 1, 'deducted' => 0, 'remaining' => 1], $balances['إضافية']);
    }

    public function test_the_leave_of_the_year_is_counted_by_type_and_only_when_approved(): void
    {
        $this->leave('sick', '2027-02-01', '2027-02-03', 3, LeaveRequest::STATUS_TAKEN);
        $this->leave('sick', '2027-04-01', '2027-04-01', 1, LeaveRequest::STATUS_APPROVED);
        $this->leave('casual', '2027-02-10', '2027-02-10', 1, LeaveRequest::STATUS_REJECTED);
        $this->leave('sick', '2026-05-01', '2026-05-04', 4, LeaveRequest::STATUS_TAKEN);

        $statement = $this->statement();

        $this->assertSame(2027, $statement['year']);
        $this->assertSame([['type' => 'مرضية', 'length' => '4 أيام']], $statement['taken']);
        $this->assertCount(4, $statement['requests']);
    }

    public function test_each_change_of_the_balance_shows_its_date_and_reason_newest_first(): void
    {
        $this->assertSame(
            ['date' => '10/3/2027', 'type' => 'إضافية', 'amount' => 1, 'reason' => 'مكافأة نقاط: يوم إجازة'],
            $this->statement()['movements'][0],
        );
    }

    public function test_the_balances_page_lists_every_employee_with_what_is_left_and_taken(): void
    {
        $day = Employee::factory()->day()->create(['status' => EmployeeStatus::Active]);
        $this->leave('sick', '2027-02-01', '2027-02-03', 3, LeaveRequest::STATUS_TAKEN);

        Livewire::actingAs($this->admin)
            ->test(ManageLeaveBalances::class)
            ->assertCanSeeTableRecords([$this->employee, $day])
            ->assertSeeInOrder(['سالم الدوسري', '27 يوماً', 'يوم واحد', 'مرضية: 3 أيام']);
    }

    public function test_the_details_open_from_the_balances_and_both_staff_lists(): void
    {
        $day = Employee::factory()->day()->create(['status' => EmployeeStatus::Active]);
        $this->entry($day, 'extra', LeaveLedgerEntry::KIND_REWARD_CREDIT, 4, 'مكافأة نقاط: أربعة أيام');

        Livewire::actingAs($this->admin)
            ->test(ManageLeaveBalances::class)
            ->mountTableAction('leaveDetails', $this->employee)
            ->assertMountedActionModalSee('مكافأة نقاط: يوم إجازة');

        Livewire::actingAs($this->admin)
            ->test(ManageEmployees::class)
            ->mountTableAction('leaveDetails', $this->employee)
            ->assertMountedActionModalSee('مكافأة نقاط: يوم إجازة');

        Livewire::actingAs($this->admin)
            ->test(ManageDayStaff::class)
            ->mountTableAction('leaveDetails', $day)
            ->assertMountedActionModalSee('مكافأة نقاط: أربعة أيام');
    }

    public function test_only_those_who_approve_leave_see_everyones_balances(): void
    {
        $viewer = User::factory()->create(['is_active' => true]);
        $viewer->givePermissionTo('employees.view');

        $this->actingAs($viewer)->get('/admin/leave-balances')->assertForbidden();

        Livewire::actingAs($viewer)
            ->test(ManageEmployees::class)
            ->assertTableActionHidden('leaveDetails', $this->employee);
    }

    public function test_an_employee_sees_only_their_own_details_in_the_portal(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('employee');
        $this->employee->update(['user_id' => $user->getKey()]);
        $other = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        $this->entry($other, 'extra', LeaveLedgerEntry::KIND_REWARD_CREDIT, 4, 'مكافأة نقاط: أربعة أيام');

        $this->actingAs($user)
            ->get('/me/my-dashboard')
            ->assertOk()
            ->assertSee('27 يوماً')
            ->assertSee('مكافأة نقاط: يوم إجازة')
            ->assertDontSee('مكافأة نقاط: أربعة أيام');
    }

    /** @return array<string, mixed> */
    private function statement(): array
    {
        return app(LeaveStatement::class)->build($this->employee, CarbonImmutable::today());
    }

    private function entry(Employee $employee, string $code, string $kind, int $amount, string $reason): void
    {
        app(LeaveLedger::class)->post(
            employee: $employee,
            type: LeaveType::query()->where('code', $code)->firstOrFail(),
            kind: $kind,
            amount: $amount,
            key: "statement:{$employee->getKey()}:{$code}:{$kind}",
            reason: $reason,
        );
    }

    private function leave(string $code, string $from, string $to, int $days, string $status): void
    {
        LeaveRequest::query()->create([
            'employee_id' => $this->employee->getKey(),
            'leave_type_id' => LeaveType::query()->where('code', $code)->value('id'),
            'starts_on' => $from,
            'ends_on' => $to,
            'days' => $days,
            'status' => $status,
        ]);
    }
}
