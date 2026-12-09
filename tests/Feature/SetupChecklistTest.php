<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Widgets\SetupChecklist;
use App\Models\Employee;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\GroupMembership;
use App\Services\PatternAssignments;
use App\Services\RosterApprover;
use App\Services\RosterGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SetupChecklistTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-01-04';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_the_checklist_shows_on_a_new_system_with_the_first_step(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $this->actingAs($admin);

        $this->assertTrue(SetupChecklist::canView());
        Livewire::test(SetupChecklist::class)
            ->assertSee('خطوات البدء')
            ->assertSee('إنشاء المجموعات');
    }

    public function test_the_checklist_hides_once_the_required_steps_are_done(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $group = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        $day = ShiftType::query()->where('code', 'day')->firstOrFail();
        $pattern = app(PatternAssignments::class)->savePattern(null, 'يومي', [
            ['shift_type_id' => $day->getKey(), 'off_label' => null],
        ]);
        app(PatternAssignments::class)->assignGroup(
            $group,
            $pattern->versions()->firstOrFail(),
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START),
        );

        $employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($employee, $group, CarbonImmutable::parse(self::START));
        app(RosterGenerator::class)->generate($group, CarbonImmutable::parse(self::START), CarbonImmutable::parse(self::START), $admin);
        app(RosterApprover::class)->approve(RosterVersion::query()->firstOrFail(), $admin);

        $this->assertSame([], collect(SetupChecklist::steps())->where('required', true)->where('done', false)->pluck('label')->all());

        $this->actingAs($admin);

        $this->assertFalse(SetupChecklist::canView());
    }

    public function test_the_checklist_is_not_shown_to_users_who_cannot_manage_rosters(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => true]));

        $this->assertFalse(SetupChecklist::canView());
    }
}
