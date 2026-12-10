<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Models\AuditLog;
use App\Models\DaySchedule;
use App\Models\Employee;
use App\Models\EmployeeGroupAssignment;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Models\RewardRule;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\EmployeeReportPdf;
use App\Services\EmployeeService;
use App\Services\GroupMembership;
use App\Services\PointsService;
use App\Services\RewardService;
use App\Services\WorkTypeMover;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StaffAndRequestFollowUpsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['is_active' => true]);
    }

    public function test_the_phone_number_is_saved_on_an_employee(): void
    {
        $employee = app(EmployeeService::class)->save([
            'employee_number' => 'E-100',
            'full_name' => 'أحمد',
            'phone' => '0501234567',
            'status' => EmployeeStatus::Active,
            'work_type' => WorkType::Shift,
        ]);

        $this->assertSame('0501234567', $employee->fresh()->phone);
    }

    public function test_deleting_an_employee_keeps_the_row_and_ends_the_group_placement(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
        app(GroupMembership::class)->assign($employee, WorkGroup::factory()->create(), now()->subDays(3));

        app(EmployeeService::class)->delete($employee, 'انتهاء العمل');

        $this->assertNull(Employee::query()->find($employee->getKey()));
        $this->assertNotNull(Employee::withTrashed()->find($employee->getKey()));
        $this->assertSame(
            now()->toDateString(),
            EmployeeGroupAssignment::query()->where('employee_id', $employee->getKey())->firstOrFail()->ends_on->toDateString(),
        );
        $this->assertTrue(AuditLog::query()->where('action', 'employee.delete')->exists());
    }

    public function test_a_deletion_needs_a_reason(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);

        $this->expectException(ValidationException::class);

        app(EmployeeService::class)->delete($employee, ' ');
    }

    public function test_a_shift_employee_moves_to_day_staff_and_their_placement_ends_the_day_before(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
        app(GroupMembership::class)->assign($employee, WorkGroup::factory()->create(), CarbonImmutable::parse('2027-01-01'));

        app(WorkTypeMover::class)->toDay(
            $employee,
            ['starts_at' => '06:00', 'ends_at' => '14:00', 'working_weekdays' => ['0', '1', '2', '3', '4', '5', '6']],
            CarbonImmutable::parse('2027-02-01'),
            'نقل إلى النهار',
        );

        $employee->refresh();

        $this->assertSame(WorkType::Day, $employee->work_type);
        $this->assertSame(
            '2027-01-31',
            EmployeeGroupAssignment::query()->where('employee_id', $employee->getKey())->firstOrFail()->ends_on->toDateString(),
        );
        $this->assertTrue(DaySchedule::query()->where('employee_id', $employee->getKey())->exists());
        $this->assertNull($employee->groupOn(CarbonImmutable::parse('2027-02-01')));
    }

    public function test_a_day_employee_moves_to_shifts_and_joins_the_group_from_that_date(): void
    {
        $employee = Employee::factory()->day()->create(['status' => EmployeeStatus::Active]);
        $group = WorkGroup::factory()->create();

        app(WorkTypeMover::class)->toShift($employee, CarbonImmutable::parse('2027-02-01'), $group, 'نقل إلى النوبات', $this->user);

        $employee->refresh();

        $this->assertSame(WorkType::Shift, $employee->work_type);
        $this->assertSame($group->getKey(), $employee->groupOn(CarbonImmutable::parse('2027-02-01'))?->getKey());
    }

    public function test_a_move_is_refused_when_a_placement_starts_on_or_after_its_date(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
        app(GroupMembership::class)->assign($employee, WorkGroup::factory()->create(), CarbonImmutable::parse('2027-03-01'));

        $this->expectException(ValidationException::class);

        app(WorkTypeMover::class)->toDay(
            $employee,
            ['starts_at' => '06:00', 'ends_at' => '14:00', 'working_weekdays' => ['0']],
            CarbonImmutable::parse('2027-02-01'),
            'نقل',
        );
    }

    public function test_deleting_an_earning_reverses_it_and_keeps_the_entry(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        $task = PointsTask::query()->where('source', 'tire_return')->firstOrFail();
        $task->update(['points' => 3]);
        $points = app(PointsService::class);

        $points->approve($points->earn($employee, $task, CarbonImmutable::parse('2027-01-04'), 'delete:e1', by: $this->user), $this->user);

        $this->assertSame(3, $points->balance($employee));

        $reversal = $points->reverseEarn('delete:e1', $this->user, 'خطأ في الإدخال');

        $this->assertNotNull($reversal);
        $this->assertSame(PointsLedgerEntry::KIND_REVERSE, $reversal->kind);
        $this->assertSame(0, $points->balance($employee));
        $this->assertSame(2, PointsLedgerEntry::query()->where('employee_id', $employee->getKey())->count());
    }

    public function test_the_backfill_opens_claims_for_employees_who_already_have_enough_points(): void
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
            'idempotency_key' => 'backfill:e1',
            'operation_date' => now()->toDateString(),
            'status' => PointsLedgerEntry::STATUS_APPROVED,
            'created_at' => now(),
        ]);

        $rewards = app(RewardService::class);

        $this->assertSame(1, $rewards->refreshAllEligibility(CarbonImmutable::today()));
        $this->assertSame(0, $rewards->refreshAllEligibility(CarbonImmutable::today()));
    }

    public function test_the_employee_report_renders_as_a_pdf(): void
    {
        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);

        $pdf = app(EmployeeReportPdf::class)->render($employee, CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-31'));

        $this->assertStringStartsWith('%PDF', $pdf);
    }
}
