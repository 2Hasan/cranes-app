<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\PointClaim;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Models\RewardRule;
use App\Models\Site;
use App\Models\TireOwner;
use App\Models\TireReturn;
use App\Models\User;
use App\Services\LeaveLedger;
use App\Services\PointsService;
use App\Services\RewardService;
use App\Services\TireReturnPoints;
use App\Services\TireStock;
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
    }

    /** Creates a tire return through the real tire stock service, the way the app does. */
    private function tireReturn(User $by): TireReturn
    {
        $stock = app(TireStock::class);
        $traffic = Site::factory()->create(['name' => 'المرور '.uniqid()]);
        $fursiya = Site::factory()->create(['name' => 'الفروسية '.uniqid()]);
        $owner = TireOwner::query()->firstOrCreate(['name' => 'ملكنا']);

        $stock->addIntake($traffic, $owner, 100, Carbon::parse('2027-01-01'), null, $by);
        $transfer = $stock->transfer($traffic, $fursiya, $owner, 20, 'أحمد', Carbon::parse('2027-01-02 09:00'), null, $by);
        $stock->recordReturn($transfer, 10, 0, 'سالم', Carbon::parse('2027-01-03 14:00'), $by);

        return TireReturn::query()->latest('id')->firstOrFail();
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
        $claims = $rewards->refreshEligibility($this->employee, now()->toImmutable());

        $this->assertCount(1, $claims);
        $this->assertSame(PointClaim::STATUS_ELIGIBLE, $claims->first()->status);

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
