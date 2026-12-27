<?php

namespace Tests\Feature;

use App\Filament\Resources\Tires\Pages\ListTireTransfers;
use App\Filament\Resources\Tires\TireTransferResource;
use App\Models\Employee;
use App\Models\Site;
use App\Models\TireOwner;
use App\Models\User;
use App\Services\TireStock;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class TirePermissionSplitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_a_user_without_any_tire_permission_cannot_open_the_tire_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $this->assertFalse(TireTransferResource::canViewAny());
        $this->get(route('tires.report'))->assertForbidden();
    }

    public function test_a_transfer_permission_shows_only_the_transfer_button(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo('tires.transfer');

        Livewire::actingAs($user)
            ->test(ListTireTransfers::class)
            ->assertSuccessful()
            ->assertActionVisible('transfer')
            ->assertActionHidden('intake')
            ->assertActionHidden('damage')
            ->assertActionHidden('returnToOwner')
            ->assertActionHidden('report')
            ->assertActionHidden('intakeRecords');
    }

    public function test_a_report_permission_allows_the_pdf_and_nothing_else(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo('tires.report');

        $this->actingAs($user)->get(route('tires.report'))->assertOk();

        Livewire::actingAs($user)
            ->test(ListTireTransfers::class)
            ->assertActionVisible('report')
            ->assertActionHidden('transfer');
    }

    public function test_a_logs_permission_hides_the_recording_buttons_on_a_transfer(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $traffic = Site::factory()->create(['name' => 'المرور']);
        $owner = TireOwner::query()->firstOrCreate(['name' => 'ملكنا']);
        app(TireStock::class)->addIntake($traffic, $owner, 100, Carbon::parse('2026-11-01'), null, $admin);
        $transfer = app(TireStock::class)->transfer(
            $traffic,
            Site::factory()->create(['name' => 'الفروسية']),
            $owner,
            10,
            Employee::factory()->count(1)->create(),
            Carbon::parse('2026-11-02 09:00:00'),
            null,
            $admin,
        );

        $viewer = User::factory()->create();
        $viewer->givePermissionTo('tires.logs');

        Livewire::actingAs($viewer)
            ->test(ListTireTransfers::class)
            ->assertActionVisible('intakeRecords')
            ->assertTableActionHidden('recordReturn', $transfer)
            ->assertTableActionVisible('editTransfer', $transfer);
    }

    public function test_a_return_permission_allows_recording_a_return(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $traffic = Site::factory()->create(['name' => 'المرور']);
        $owner = TireOwner::query()->firstOrCreate(['name' => 'ملكنا']);
        app(TireStock::class)->addIntake($traffic, $owner, 100, Carbon::parse('2026-11-01'), null, $admin);
        $transfer = app(TireStock::class)->transfer(
            $traffic,
            Site::factory()->create(['name' => 'الفروسية']),
            $owner,
            10,
            Employee::factory()->count(1)->create(),
            Carbon::parse('2026-11-02 09:00:00'),
            null,
            $admin,
        );

        $returner = User::factory()->create();
        $returner->givePermissionTo('tires.return');

        Livewire::actingAs($returner)
            ->test(ListTireTransfers::class)
            ->assertTableActionVisible('recordReturn', $transfer)
            ->assertTableActionHidden('editTransfer', $transfer);
    }
}
