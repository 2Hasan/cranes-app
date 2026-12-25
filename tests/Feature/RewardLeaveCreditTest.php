<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\PointClaims\Pages\ManagePointClaims;
use App\Filament\Resources\RewardRules\Pages\ManageRewardRules;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\PointClaim;
use App\Models\PointsLedgerEntry;
use App\Models\RewardRule;
use App\Models\User;
use App\Services\LeaveLedger;
use App\Services\PointsService;
use App\Services\RewardService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class RewardLeaveCreditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Employee $employee;

    private LeaveType $extra;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        $this->employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        $this->extra = LeaveType::query()->where('code', 'extra')->firstOrFail();

        PointsLedgerEntry::query()->create([
            'employee_id' => $this->employee->getKey(),
            'kind' => PointsLedgerEntry::KIND_EARN,
            'points' => 5,
            'idempotency_key' => 'credit:e1',
            'operation_date' => now()->toDateString(),
            'status' => PointsLedgerEntry::STATUS_APPROVED,
            'created_at' => now(),
        ]);
    }

    public function test_an_approved_leave_reward_goes_to_the_extra_leave_balance_and_the_page_says_so(): void
    {
        $claim = $this->claim($this->rule(days: 1));

        Livewire::actingAs($this->admin)
            ->test(ManagePointClaims::class)
            ->callTableAction('approve', $claim)
            ->assertNotified('تم اعتماد المكافأة وصرفها')
            ->assertSee('يوم واحد، إضافية');

        $this->assertSame(1, $this->balance());
        $this->assertSame(3, app(PointsService::class)->balance($this->employee));
    }

    public function test_a_leave_reward_without_its_days_is_not_approved_and_takes_no_points(): void
    {
        $claim = $this->claim($this->rule(days: null));

        try {
            app(RewardService::class)->approve($claim, $this->admin);
            $this->fail('A leave reward that adds no days must not take the points.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('اجازة اضافية يوم واحد', $exception->getMessage());
        }

        $this->assertSame(PointClaim::STATUS_REQUESTED, $claim->fresh()->status);
        $this->assertSame(5, app(PointsService::class)->balance($this->employee));
    }

    public function test_approving_a_leave_reward_whose_rule_has_no_days_asks_for_them_and_adds_them(): void
    {
        $rule = $this->rule(days: null);
        $claim = $this->claim($rule);

        $page = Livewire::actingAs($this->admin)
            ->test(ManagePointClaims::class)
            ->callTableAction('approve', $claim, ['days' => null])
            ->assertHasTableActionErrors(['days' => 'required']);

        $this->assertSame(PointClaim::STATUS_REQUESTED, $claim->fresh()->status);

        $page->setTableActionData(['days' => 1])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified('تم اعتماد المكافأة وصرفها');

        $this->assertSame(1, $this->balance());
        $this->assertSame(3, app(PointsService::class)->balance($this->employee));
        $this->assertSame(1, $rule->fresh()->reward_days);
        $this->assertDatabaseHas('audit_logs', ['action' => 'reward.rule_days']);
    }

    public function test_the_days_given_at_approval_never_replace_those_of_the_rule(): void
    {
        $rule = $this->rule(days: 1);

        app(RewardService::class)->approve($this->claim($rule), $this->admin, days: 9);

        $this->assertSame(1, $this->balance());
        $this->assertSame(1, $rule->fresh()->reward_days);
    }

    public function test_a_value_reward_is_shown_as_one_that_adds_no_days(): void
    {
        $this->claim($this->rule(days: null, type: RewardRule::TYPE_VALUE), PointClaim::STATUS_APPROVED);

        Livewire::actingAs($this->admin)
            ->test(ManagePointClaims::class)
            ->assertSee('مكافأة مالية، بلا أيام');
    }

    public function test_a_leave_rule_needs_its_days_and_a_value_rule_does_not(): void
    {
        Livewire::actingAs($this->admin)
            ->test(ManageRewardRules::class)
            ->callAction('create', ['name' => 'يوم إجازة', 'points_required' => 2, 'reward_type' => RewardRule::TYPE_LEAVE_DAYS, 'reward_days' => null])
            ->assertHasActionErrors(['reward_days' => 'required']);

        Livewire::actingAs($this->admin)
            ->test(ManageRewardRules::class)
            ->callAction('create', ['name' => 'مبلغ', 'points_required' => 2, 'reward_type' => RewardRule::TYPE_VALUE, 'reward_value' => 10])
            ->assertHasNoActionErrors();
    }

    public function test_a_reward_approved_before_its_rule_had_days_is_added_to_the_balance_once(): void
    {
        $rule = $this->rule(days: null);
        $claim = $this->claim($rule, PointClaim::STATUS_APPROVED);

        Livewire::actingAs($this->admin)
            ->test(ManagePointClaims::class)
            ->assertSee('لم يُضف إلى الرصيد')
            ->callTableAction('credit', $claim, ['days' => 1])
            ->assertNotified('تمت الإضافة إلى الرصيد')
            ->assertTableActionHidden('credit', $claim);

        $this->assertSame(1, $this->balance());
        $this->assertSame(1, $rule->fresh()->reward_days);
        $this->assertSame(5, app(PointsService::class)->balance($this->employee));
        $this->assertDatabaseHas('audit_logs', ['action' => 'reward.credit']);

        $this->expectException(ValidationException::class);

        app(RewardService::class)->credit($claim->fresh(), $this->admin);
    }

    public function test_giving_a_rule_its_days_adds_them_for_the_rewards_approved_before(): void
    {
        $rule = $this->rule(days: null);
        $this->claim($rule, PointClaim::STATUS_APPROVED);
        $this->claim($rule, PointClaim::STATUS_REQUESTED);

        $page = Livewire::actingAs($this->admin)
            ->test(ManageRewardRules::class)
            ->callTableAction('edit', $rule, ['reward_days' => 1])
            ->assertHasNoTableActionErrors()
            ->assertNotified('أُضيفت أيام المكافآت المعتمدة من قبل إلى الرصيد');

        $this->assertSame(1, $this->balance());
        $this->assertSame(5, app(PointsService::class)->balance($this->employee));

        $page->callTableAction('edit', $rule, ['reward_days' => 3]);

        $this->assertSame(1, $this->balance());
    }

    public function test_days_given_at_approval_also_reach_the_rewards_approved_before(): void
    {
        $rule = $this->rule(days: null);
        $this->claim($rule, PointClaim::STATUS_APPROVED);
        $waiting = $this->claim($rule);

        app(RewardService::class)->approve($waiting, $this->admin, days: 1);

        $this->assertSame(2, $this->balance());
        $this->assertSame(3, app(PointsService::class)->balance($this->employee));
    }

    public function test_a_money_rule_turned_into_leave_adds_nothing_by_itself_for_what_was_already_paid(): void
    {
        $rule = $this->rule(days: null, type: RewardRule::TYPE_VALUE);
        $claim = $this->claim($rule, PointClaim::STATUS_APPROVED);

        Livewire::actingAs($this->admin)
            ->test(ManageRewardRules::class)
            ->callTableAction('edit', $rule, ['reward_type' => RewardRule::TYPE_LEAVE_DAYS, 'reward_days' => 1])
            ->assertHasNoTableActionErrors();

        $this->assertSame(0, $this->balance());
        $this->assertTrue($claim->fresh()->isMissingLeaveCredit());
    }

    public function test_the_update_adds_the_days_of_rewards_approved_before_it_once(): void
    {
        $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();
        $toAnnual = $this->rule(days: 2);
        $toAnnual->update(['leave_type_id' => $annual->getKey()]);
        $rule = $this->rule(days: 1);

        $missing = $this->claim($rule, PointClaim::STATUS_APPROVED);
        $this->claim($toAnnual, PointClaim::STATUS_APPROVED);
        $this->claim($rule, PointClaim::STATUS_REQUESTED);
        $this->claim($this->rule(days: null), PointClaim::STATUS_APPROVED);
        $this->claim($this->rule(days: 4, type: RewardRule::TYPE_VALUE), PointClaim::STATUS_APPROVED);
        app(RewardService::class)->approve($this->claim($rule), $this->admin);

        $update = require database_path('migrations/2026_12_25_100200_credit_leave_of_approved_rewards.php');
        $update->up();
        $update->up();

        $this->assertSame(2, $this->balance());
        $this->assertSame(2, app(LeaveLedger::class)->balance($this->employee, $annual));
        $this->assertFalse($missing->fresh()->isMissingLeaveCredit());
    }

    public function test_only_an_approved_leave_reward_can_be_added_later(): void
    {
        $waiting = $this->claim($this->rule(days: 1));
        $value = $this->claim($this->rule(days: null, type: RewardRule::TYPE_VALUE), PointClaim::STATUS_APPROVED);

        foreach ([$waiting, $value] as $claim) {
            try {
                app(RewardService::class)->credit($claim, $this->admin);
                $this->fail('Only an approved leave reward has days to add.');
            } catch (ValidationException) {
                $this->assertSame(0, $this->balance());
            }
        }
    }

    public function test_numbers_in_tables_use_western_digits(): void
    {
        // Some servers write the digits of «ar» as «٢»; ar_EG does so everywhere.
        config(['app.locale' => 'ar_EG']);
        $this->claim($this->rule(days: 1));

        Livewire::actingAs($this->admin)
            ->test(ManagePointClaims::class)
            ->assertDontSee('٢');
    }

    private function balance(): int
    {
        return app(LeaveLedger::class)->balance($this->employee, $this->extra);
    }

    private function rule(?int $days, string $type = RewardRule::TYPE_LEAVE_DAYS): RewardRule
    {
        return RewardRule::query()->create([
            'name' => 'اجازة اضافية يوم واحد',
            'points_required' => 2,
            'reward_type' => $type,
            'reward_days' => $days,
            'is_active' => true,
        ]);
    }

    private function claim(RewardRule $rule, string $status = PointClaim::STATUS_REQUESTED): PointClaim
    {
        return PointClaim::query()->create([
            'employee_id' => $this->employee->getKey(),
            'reward_rule_id' => $rule->getKey(),
            'status' => $status,
            'points_snapshot' => 2,
            'requested_at' => now(),
        ]);
    }
}
