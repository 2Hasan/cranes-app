<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Employee\Pages\EmployeeLogin;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Notifications\WorkforceNotification;
use App\Services\GroupMembership;
use App\Services\LeaveLedger;
use App\Services\LeaveRequests;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmployeePortalTest extends TestCase
{
    use RefreshDatabase;

    private function linkedEmployee(string $number, string $name): array
    {
        $user = User::factory()->create(['is_active' => true, 'email' => strtolower($number).'@example.test']);
        $employee = Employee::factory()->create([
            'employee_number' => $number,
            'full_name' => $name,
            'status' => EmployeeStatus::Active,
            'user_id' => $user->getKey(),
        ]);

        return [$user, $employee];
    }

    public function test_an_employee_number_signs_in_as_the_linked_account(): void
    {
        [$user] = $this->linkedEmployee('7001', 'أحمد');

        $this->assertSame($user->email, EmployeeLogin::resolveEmail('7001'));
        $this->assertSame('someone@example.test', EmployeeLogin::resolveEmail('someone@example.test'));
    }

    public function test_only_a_linked_employee_can_open_the_portal(): void
    {
        $plain = User::factory()->create(['is_active' => true]);
        [$linked] = $this->linkedEmployee('7002', 'سالم');

        $this->actingAs($plain)->get('/me/my-dashboard')->assertForbidden();
        $this->actingAs($linked)->get('/me/my-dashboard')->assertOk();
    }

    public function test_the_portal_shows_only_the_signed_in_employees_own_data(): void
    {
        [$userA, $employeeA] = $this->linkedEmployee('7003', 'خالد الأول');
        [, $employeeB] = $this->linkedEmployee('8004', 'ماجد الثاني');

        $group = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        app(GroupMembership::class)->assign($employeeB, $group, CarbonImmutable::parse('2027-01-04'));

        $extra = LeaveType::query()->where('code', 'extra')->firstOrFail();
        app(LeaveLedger::class)->accrueAnnual($employeeB, LeaveType::query()->where('code', 'annual')->firstOrFail(), 2027);

        $this->actingAs($userA)
            ->get('/me/my-dashboard')
            ->assertOk()
            ->assertSee('7003')
            ->assertDontSee('8004')
            ->assertDontSee('ماجد الثاني');
    }

    public function test_a_leave_request_notifies_the_supervisors_who_approve_it(): void
    {
        Notification::fake();

        $supervisor = User::factory()->create(['is_active' => true]);
        $supervisor->assignRole('supervisor');

        [, $employee] = $this->linkedEmployee('7005', 'عبدالله');

        app(LeaveRequests::class)->submit(
            $employee,
            LeaveType::query()->where('code', 'casual')->firstOrFail(),
            CarbonImmutable::parse('2027-02-01'),
            CarbonImmutable::parse('2027-02-01'),
            null,
            $employee->user,
        );

        Notification::assertSentTo($supervisor, WorkforceNotification::class);
    }
}
