<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\PointsTasks\Pages\ManagePointsTasks;
use App\Filament\Resources\Tires\Pages\ListTireTransfers;
use App\Models\Employee;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Models\PointsUnmatched;
use App\Models\Site;
use App\Models\TireOwner;
use App\Models\TireTransfer;
use App\Models\User;
use App\Services\PointsService;
use App\Services\TireStock;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Who took the cones to another site is chosen from the employees, and the transfer counts in the points of each of them.
 */
class TireTransferEmployeesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Employee $salem;

    private Employee $khaled;

    private Site $from;

    private Site $to;

    private TireOwner $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        $this->worth(3);

        $this->salem = Employee::factory()->create(['full_name' => 'سالم']);
        $this->khaled = Employee::factory()->create(['full_name' => 'خالد']);

        $this->from = Site::factory()->create(['name' => 'المرور']);
        $this->to = Site::factory()->create(['name' => 'الفروسية']);
        $this->owner = TireOwner::query()->firstOrCreate(['name' => 'ملكنا']);
        app(TireStock::class)->addIntake($this->from, $this->owner, 500, Carbon::parse('2027-01-01'), null, $this->admin);
    }

    /** Sets how many points a transfer is worth. */
    private function worth(int $points): void
    {
        PointsTask::query()->where('source', 'tire_transfer')->update(['points' => $points]);
    }

    /** @param  list<Employee>  $employees */
    private function transfer(array $employees): TireTransfer
    {
        return app(TireStock::class)->transfer($this->from, $this->to, $this->owner, 100, collect($employees), Carbon::parse('2027-01-02 09:00'), null, $this->admin);
    }

    /** A transfer as they were recorded when the name was typed. */
    private function typedTransfer(string $name): TireTransfer
    {
        return TireTransfer::query()->create([
            'from_site_id' => $this->from->getKey(),
            'to_site_id' => $this->to->getKey(),
            'tire_owner_id' => $this->owner->getKey(),
            'quantity' => 100,
            'handled_by' => $name,
            'moved_at' => '2027-01-02 09:00:00',
            'created_by' => $this->admin->getKey(),
        ]);
    }

    /** @param  list<Employee>  $employees */
    private function edit(TireTransfer $transfer, array $employees): void
    {
        app(TireStock::class)->updateTransfer($transfer, $this->from, $this->to, $this->owner, 100, collect($employees), Carbon::parse('2027-01-02 09:00'), null);
    }

    /** The points someone has: what waits for approval and what was approved, less what was taken back. */
    private function points(Employee $employee): int
    {
        return (int) PointsLedgerEntry::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', '!=', PointsLedgerEntry::STATUS_REJECTED)
            ->sum('points');
    }

    private function approveAll(): void
    {
        PointsLedgerEntry::query()->where('status', PointsLedgerEntry::STATUS_PENDING)->get()
            ->each(fn (PointsLedgerEntry $entry) => app(PointsService::class)->approve($entry, $this->admin));
    }

    public function test_those_who_took_the_cones_are_chosen_and_each_earns_the_points(): void
    {
        $suspended = Employee::factory()->create(['full_name' => 'موقوف', 'status' => EmployeeStatus::Suspended]);
        $form = [
            'from_site_name' => 'المرور',
            'owner_name' => 'ملكنا',
            'to_site_name' => 'الفروسية',
            'quantity' => 100,
            'moved_at' => '2027-01-02 09:00:00',
        ];

        Livewire::actingAs($this->admin)
            ->test(ListTireTransfers::class)
            ->callAction('transfer', [...$form, 'employee_ids' => []])
            ->assertHasActionErrors(['employee_ids' => 'required']);
        Livewire::actingAs($this->admin)
            ->test(ListTireTransfers::class)
            ->callAction('transfer', [...$form, 'employee_ids' => [$suspended->getKey()]])
            ->assertHasActionErrors(['employee_ids.0']);
        Livewire::actingAs($this->admin)
            ->test(ListTireTransfers::class)
            ->callAction('transfer', [...$form, 'employee_ids' => [$this->salem->getKey(), $this->khaled->getKey()]])
            ->assertHasNoActionErrors();

        $transfer = TireTransfer::query()->sole();
        $this->assertSame('خالد، سالم', $transfer->handled_by);
        $this->assertEqualsCanonicalizing([$this->salem->getKey(), $this->khaled->getKey()], $transfer->employees->modelKeys());
        $this->assertSame([3, 3], [$this->points($this->salem), $this->points($this->khaled)]);

        $entry = PointsLedgerEntry::query()->where('employee_id', $this->salem->getKey())->sole();
        $this->assertSame(PointsLedgerEntry::STATUS_PENDING, $entry->status);
        $this->assertSame('نقل مطاط #'.$transfer->getKey(), $entry->reference);
        $this->assertSame('2027-01-02', $entry->operation_date->toDateString());
    }

    public function test_a_transfer_needs_someone_who_took_it(): void
    {
        $this->expectException(ValidationException::class);

        $this->transfer([]);
    }

    public function test_taking_the_cones_and_bringing_them_back_both_count(): void
    {
        PointsTask::query()->where('source', PointsTask::SOURCE_TIRE_RETURN)->update(['points' => 2]);

        $transfer = $this->transfer([$this->salem]);
        app(TireStock::class)->recordReturn($transfer, 100, 0, collect([$this->salem]), Carbon::parse('2027-01-03 14:00'), $this->admin);

        $this->assertSame(5, $this->points($this->salem));
    }

    public function test_the_daily_sync_counts_a_transfer_once_and_only_when_it_is_worth_something(): void
    {
        $this->worth(0);
        $this->transfer([$this->salem, $this->khaled]);
        $this->assertSame(0, PointsLedgerEntry::query()->count());

        $this->worth(3);
        Artisan::call('points:sync-tires');
        Artisan::call('points:sync-tires');

        $this->assertSame([3, 3], [$this->points($this->salem), $this->points($this->khaled)]);
    }

    public function test_changing_who_took_it_moves_the_points(): void
    {
        $transfer = $this->transfer([$this->salem, $this->khaled]);
        $this->approveAll();
        $omar = Employee::factory()->create(['full_name' => 'عمر']);

        $this->edit($transfer, [$this->khaled, $omar]);

        $this->assertSame('خالد، عمر', $transfer->fresh()->handled_by);
        $this->assertSame([0, 3, 3], [$this->points($this->salem), $this->points($this->khaled), $this->points($omar)]);
    }

    public function test_an_edit_cannot_leave_a_transfer_without_anyone(): void
    {
        $transfer = $this->transfer([$this->salem]);

        $this->expectException(ValidationException::class);

        $this->edit($transfer, []);
    }

    public function test_deleting_a_transfer_takes_back_its_points_and_those_of_its_returns(): void
    {
        PointsTask::query()->where('source', PointsTask::SOURCE_TIRE_RETURN)->update(['points' => 2]);
        $transfer = $this->transfer([$this->salem]);
        app(TireStock::class)->recordReturn($transfer, 100, 0, collect([$this->khaled]), Carbon::parse('2027-01-03 14:00'), $this->admin);
        $this->approveAll();
        $this->assertSame([3, 2], [$this->points($this->salem), $this->points($this->khaled)]);

        app(TireStock::class)->deleteTransfer($transfer);

        $this->assertSame([0, 0], [$this->points($this->salem), $this->points($this->khaled)]);
    }

    public function test_an_old_transfer_earns_nothing_until_employees_are_chosen(): void
    {
        $this->khaled->update(['user_id' => $this->admin->getKey()]);
        $transfer = $this->typedTransfer('أبو سالم');

        Artisan::call('points:sync-tires');
        $this->edit($transfer, []);

        $this->assertSame('أبو سالم', $transfer->fresh()->handled_by);
        $this->assertSame([0, 0], [PointsLedgerEntry::query()->count(), PointsUnmatched::query()->count()]);

        $this->edit($transfer, [$this->salem]);

        $this->assertSame('سالم', $transfer->fresh()->handled_by);
        $this->assertSame([3, 0], [$this->points($this->salem), $this->points($this->khaled)]);
    }

    public function test_the_edit_window_opens_with_those_chosen_and_changes_them(): void
    {
        $transfer = $this->transfer([$this->salem]);

        Livewire::actingAs($this->admin)
            ->test(ListTireTransfers::class)
            ->mountTableAction('editTransfer', $transfer)
            ->assertSchemaStateSet(['employee_ids' => [$this->salem->getKey()]])
            ->setTableActionData(['employee_ids' => [$this->khaled->getKey()]])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertSame('خالد', $transfer->fresh()->handled_by);
    }

    public function test_many_names_fit_in_one_transfer(): void
    {
        $many = Employee::factory()->count(12)->create(['full_name' => str_repeat('اسم طويل ', 10)]);

        $transfer = $this->transfer($many->all());

        $this->assertSame(12, substr_count($transfer->fresh()->handled_by, '، ') + 1);
    }

    public function test_the_transfer_task_starts_with_what_a_return_is_worth_and_has_its_own_value(): void
    {
        PointsTask::query()->where('source', 'tire_transfer')->delete();
        PointsTask::query()->where('source', PointsTask::SOURCE_TIRE_RETURN)->update(['points' => 7, 'approves_automatically' => true]);

        (require database_path('migrations/2026_12_26_100100_add_points_task_for_tire_transfers.php'))->up();

        $task = PointsTask::query()->where('source', 'tire_transfer')->sole();
        $this->assertSame([7, true, true], [(int) $task->points, $task->approves_automatically, $task->is_active]);

        Livewire::actingAs($this->admin)
            ->test(ManagePointsTasks::class)
            ->callTableAction('edit', $task, ['points' => 4])
            ->assertHasNoTableActionErrors();

        $this->assertSame([4, 7], [(int) $task->fresh()->points, (int) PointsTask::query()->where('source', PointsTask::SOURCE_TIRE_RETURN)->sole()->points]);
    }
}
