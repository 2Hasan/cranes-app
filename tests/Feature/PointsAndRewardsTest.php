<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\PointClaim;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Models\PointsUnmatched;
use App\Models\RewardRule;
use App\Models\Site;
use App\Models\TireOwner;
use App\Models\TireReturn;
use App\Models\User;
use App\Services\LeaveLedger;
use App\Services\PointsDashboard;
use App\Services\PointsService;
use App\Services\RewardService;
use App\Services\TireReturnPoints;
use App\Services\TireStock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class PointsAndRewardsTest extends TestCase
{
    use RefreshDatabase;

    private User $recorder;

    private Employee $employee;

    private PointsTask $tireTask;

    protected function setUp(): void
    {
        parent::setUp();

        $this->recorder = User::factory()->create(['is_active' => true]);
        $this->employee = Employee::factory()->create(['status' => EmployeeStatus::Active, 'user_id' => $this->recorder->getKey()]);
        $this->tireTask = PointsTask::query()->where('source', 'tire_return')->firstOrFail();
        $this->tireTask->update(['points' => 1]);
    }

    /** A tire return recorded when the name was typed: no employees are on it, so its recorder counts. */
    private function tireReturn(User $by): TireReturn
    {
        $stock = app(TireStock::class);
        $traffic = Site::factory()->create(['name' => 'المرور '.uniqid()]);
        $fursiya = Site::factory()->create(['name' => 'الفروسية '.uniqid()]);
        $owner = TireOwner::query()->firstOrCreate(['name' => 'ملكنا']);

        $stock->addIntake($traffic, $owner, 100, Carbon::parse('2027-01-01'), null, $by);
        $transfer = $stock->transfer($traffic, $fursiya, $owner, 20, 'أحمد', Carbon::parse('2027-01-02 09:00'), null, $by);
        $return = TireReturn::query()->create([
            'tire_transfer_id' => $transfer->getKey(),
            'returned_quantity' => 10,
            'damaged_quantity' => 0,
            'returned_by' => 'سالم',
            'returned_at' => '2027-01-03 14:00:00',
            'created_by' => $by->getKey(),
        ]);
        app(TireReturnPoints::class)->record($return);

        return $return;
    }

    public function test_a_tire_return_becomes_a_pending_entry_for_the_linked_employee(): void
    {
        $return = $this->tireReturn($this->recorder);

        $entry = PointsLedgerEntry::query()->where('idempotency_key', 'tire_return:'.$return->getKey())->firstOrFail();

        $this->assertSame($this->employee->getKey(), $entry->employee_id);
        $this->assertSame(PointsLedgerEntry::STATUS_PENDING, $entry->status);
        $this->assertSame(0, app(PointsService::class)->balance($this->employee));

        app(PointsService::class)->approve($entry, $this->recorder);

        $this->assertSame(1, app(PointsService::class)->balance($this->employee));
    }

    public function test_a_return_by_an_account_without_an_employee_goes_to_the_unmatched_list(): void
    {
        $stranger = User::factory()->create(['is_active' => true]);

        $return = $this->tireReturn($stranger);

        $this->assertDatabaseHas('points_unmatched', ['source_type' => 'tire_return', 'source_id' => $return->getKey(), 'status' => 'open']);
        $this->assertDatabaseMissing('points_ledger_entries', ['idempotency_key' => 'tire_return:'.$return->getKey()]);
    }

    public function test_running_the_sync_again_never_counts_a_return_twice(): void
    {
        $return = $this->tireReturn($this->recorder);

        app(TireReturnPoints::class)->record($return);
        Artisan::call('points:sync-tire-returns');
        Artisan::call('points:sync-tire-returns');

        $this->assertSame(1, PointsLedgerEntry::query()->where('idempotency_key', 'tire_return:'.$return->getKey())->count());
    }

    public function test_a_deleted_return_takes_its_points_back(): void
    {
        $return = $this->tireReturn($this->recorder);
        $entry = PointsLedgerEntry::query()->where('idempotency_key', 'tire_return:'.$return->getKey())->firstOrFail();
        app(PointsService::class)->approve($entry, $this->recorder);

        $return->delete();

        $this->assertSame(0, app(PointsService::class)->balance($this->employee));
        $this->assertDatabaseHas('points_ledger_entries', ['idempotency_key' => 'reverse:tire_return:'.$return->getKey()]);
    }

    public function test_deleting_a_return_whose_points_were_refused_takes_nothing(): void
    {
        $return = $this->tireReturn($this->recorder);
        app(PointsService::class)->reject(PointsLedgerEntry::query()->where('source_id', $return->getKey())->firstOrFail(), $this->recorder, 'مكرر');

        $return->delete();

        $this->assertSame(0, app(PointsService::class)->balance($this->employee));
    }

    public function test_a_tire_task_worth_zero_records_nothing_until_the_manager_sets_a_value(): void
    {
        $this->tireTask->update(['points' => 0]);
        $return = $this->tireReturn($this->recorder);

        $this->assertDatabaseMissing('points_ledger_entries', ['idempotency_key' => 'tire_return:'.$return->getKey()]);

        $this->tireTask->update(['points' => 2]);
        app(TireReturnPoints::class)->syncAll();

        $this->assertDatabaseHas('points_ledger_entries', ['idempotency_key' => 'tire_return:'.$return->getKey(), 'points' => 2]);
    }

    public function test_a_supervisor_assigns_an_unmatched_return_to_an_employee_once(): void
    {
        $stranger = User::factory()->create(['is_active' => true]);
        $return = $this->tireReturn($stranger);
        $unmatched = PointsUnmatched::query()->where('source_id', $return->getKey())->firstOrFail();

        app(TireReturnPoints::class)->assign($unmatched, $this->employee, $this->recorder);

        $unmatched->refresh();
        $this->assertSame(PointsUnmatched::STATUS_RESOLVED, $unmatched->status);
        $this->assertSame(1, PointsLedgerEntry::query()->where('idempotency_key', 'tire_return:'.$return->getKey())->count());

        $this->expectException(ValidationException::class);

        app(TireReturnPoints::class)->assign($unmatched, $this->employee, $this->recorder);
    }

    public function test_a_rejected_unmatched_return_cannot_be_assigned_later(): void
    {
        $stranger = User::factory()->create(['is_active' => true]);
        $return = $this->tireReturn($stranger);
        $unmatched = PointsUnmatched::query()->where('source_id', $return->getKey())->firstOrFail();

        app(TireReturnPoints::class)->reject($unmatched, $this->recorder, 'مكرر');

        $this->expectException(ValidationException::class);

        app(TireReturnPoints::class)->assign($unmatched->refresh(), $this->employee, $this->recorder);
    }

    public function test_the_ledger_cannot_be_edited_or_deleted(): void
    {
        $entry = PointsLedgerEntry::query()->create([
            'employee_id' => $this->employee->getKey(),
            'kind' => PointsLedgerEntry::KIND_ADJUST,
            'points' => 5,
            'idempotency_key' => 'test:adjust',
            'operation_date' => now()->toDateString(),
            'status' => PointsLedgerEntry::STATUS_APPROVED,
            'created_at' => now(),
        ]);

        $this->expectException(LogicException::class);

        $entry->update(['points' => 99]);
    }

    public function test_a_reward_becomes_eligible_requests_and_pays_once(): void
    {
        $rule = RewardRule::query()->create([
            'name' => '10 نقاط = يوم إجازة',
            'points_required' => 2,
            'reward_type' => RewardRule::TYPE_LEAVE_DAYS,
            'reward_days' => 1,
            'is_active' => true,
        ]);

        $manager = User::factory()->create(['is_active' => true]);
        $points = app(PointsService::class);
        $task = $this->tireTask;

        $points->approve($points->earn($this->employee, $task, now()->toImmutable(), 'test:e1', by: $manager), $manager);
        $points->approve($points->earn($this->employee, $task, now()->toImmutable(), 'test:e2', by: $manager), $manager);

        $rewards = app(RewardService::class);

        // Approving the second earning already opened the claim, so the check finds nothing new.
        $this->assertCount(0, $rewards->refreshEligibility($this->employee, now()->toImmutable()));

        $claims = PointClaim::query()
            ->where('employee_id', $this->employee->getKey())
            ->where('status', PointClaim::STATUS_ELIGIBLE)
            ->get();

        $this->assertCount(1, $claims);

        $claim = $rewards->request($claims->first());
        $rewards->approve($claim, $manager);

        $this->assertSame(0, $points->balance($this->employee));
        $this->assertSame(1, app(LeaveLedger::class)->balance($this->employee, LeaveType::query()->where('code', 'extra')->firstOrFail()));

        $this->expectException(ValidationException::class);

        $rewards->approve($claim->fresh(), $manager);
    }

    public function test_a_manual_entry_waits_for_approval_and_a_rejection_needs_a_reason(): void
    {
        $manager = User::factory()->create(['is_active' => true]);
        $task = PointsTask::query()->where('source', 'manual')->firstOrFail();

        $entries = app(PointsService::class)->manual([$this->employee], $task, now()->toImmutable(), 'غسل الرافعة', $manager);
        $entry = $entries->first();

        $this->assertSame(PointsLedgerEntry::STATUS_PENDING, $entry->status);

        $this->expectException(ValidationException::class);

        app(PointsService::class)->reject($entry, $manager, '');
    }

    public function test_the_dashboard_counts_only_approved_points_and_the_unmatched_and_dashboard_pages_open(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        app(PointsService::class)->manual([$this->employee], $this->tireTask, CarbonImmutable::parse('2027-01-04'), 'اختبار', $admin);
        $pending = PointsLedgerEntry::query()->where('employee_id', $this->employee->getKey())->firstOrFail();

        $dashboard = app(PointsDashboard::class)->build(CarbonImmutable::parse('2027-01-10'));
        $this->assertSame(0, $dashboard['summary']['balance']);
        $this->assertSame(1, $dashboard['summary']['earningsWaiting']);

        app(PointsService::class)->approve($pending, $admin);

        $dashboard = app(PointsDashboard::class)->build(CarbonImmutable::parse('2027-01-10'));
        $this->assertSame(1, $dashboard['summary']['balance']);
        $this->assertSame($this->employee->full_name, $dashboard['top'][0]['name']);

        $this->actingAs($admin)->get('/admin/points-dashboard')->assertOk();
        $this->actingAs($admin)->get('/admin/points-unmatched')->assertOk();
    }

    public function test_the_points_and_reward_pages_open_for_an_admin(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $this->actingAs($admin)->get('/admin/points-tasks')->assertOk();
        $this->actingAs($admin)->get('/admin/points-entries')->assertOk();
        $this->actingAs($admin)->get('/admin/reward-rules')->assertOk();
        $this->actingAs($admin)->get('/admin/point-claims')->assertOk();
    }
}
