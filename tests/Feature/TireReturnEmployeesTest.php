<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\TireReturns\Pages\ManageTireReturns;
use App\Filament\Resources\Tires\Pages\ListTireTransfers;
use App\Models\Employee;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Models\PointsUnmatched;
use App\Models\Site;
use App\Models\TireOwner;
use App\Models\TireReturn;
use App\Models\TireTransfer;
use App\Models\User;
use App\Services\PointsService;
use App\Services\TirePoints;
use App\Services\TireStock;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Who brought the cones back is chosen from the employees, and the return counts in the points of each of them.
 */
class TireReturnEmployeesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private TireTransfer $transfer;

    private Employee $salem;

    private Employee $khaled;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        PointsTask::query()->where('source', PointsTask::SOURCE_TIRE_RETURN)->update(['points' => 2]);

        $this->salem = Employee::factory()->create(['full_name' => 'سالم']);
        $this->khaled = Employee::factory()->create(['full_name' => 'خالد']);

        $from = Site::factory()->create(['name' => 'المرور']);
        $owner = TireOwner::query()->firstOrCreate(['name' => 'ملكنا']);
        app(TireStock::class)->addIntake($from, $owner, 500, Carbon::parse('2027-01-01'), null, $this->admin);
        $this->transfer = app(TireStock::class)->transfer($from, Site::factory()->create(['name' => 'الفروسية']), $owner, 100, collect([Employee::factory()->create(['full_name' => 'أحمد'])]), Carbon::parse('2027-01-02 09:00'), null, $this->admin);
    }

    /** @param  list<Employee>  $employees */
    private function return(array $employees): TireReturn
    {
        return app(TireStock::class)->recordReturn($this->transfer, 10, 0, collect($employees), Carbon::parse('2027-01-03 14:00'), $this->admin);
    }

    /** A return as they were recorded when the name was typed. */
    private function typedReturn(string $name): TireReturn
    {
        $return = TireReturn::query()->create([
            'tire_transfer_id' => $this->transfer->getKey(),
            'returned_quantity' => 10,
            'damaged_quantity' => 0,
            'returned_by' => $name,
            'returned_at' => '2027-01-03 14:00:00',
            'created_by' => $this->admin->getKey(),
        ]);
        app(TirePoints::class)->record($return);

        return $return;
    }

    /** @param  list<Employee>  $employees */
    private function edit(TireReturn $return, array $employees): void
    {
        app(TireStock::class)->updateReturn($return, 10, 0, collect($employees), Carbon::parse('2027-01-03 14:00'));
    }

    /** The points a return counts for someone: what waits for approval and what was approved, less what was taken back. */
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

    public function test_the_employees_are_chosen_when_a_return_is_recorded(): void
    {
        $suspended = Employee::factory()->create(['full_name' => 'موقوف', 'status' => EmployeeStatus::Suspended]);

        Livewire::actingAs($this->admin)
            ->test(ListTireTransfers::class)
            ->callTableAction('recordReturn', $this->transfer, [
                'returned_quantity' => 60,
                'damaged_quantity' => 10,
                'employee_ids' => [$this->salem->getKey(), $this->khaled->getKey()],
                'returned_at' => '2027-01-03 14:00:00',
            ])
            ->assertHasNoTableActionErrors()
            ->callTableAction('recordReturn', $this->transfer, [
                'returned_quantity' => 1,
                'employee_ids' => [$suspended->getKey()],
            ])
            ->assertHasTableActionErrors(['employee_ids.0']);

        $return = TireReturn::query()->sole();
        $this->assertSame('خالد، سالم', $return->returned_by);
        $this->assertEqualsCanonicalizing([$this->salem->getKey(), $this->khaled->getKey()], $return->employees->modelKeys());
        $this->assertSame([2, 2], [$this->points($this->salem), $this->points($this->khaled)]);
    }

    public function test_a_return_needs_someone_who_brought_it_back(): void
    {
        $this->expectException(ValidationException::class);

        $this->return([]);
    }

    public function test_the_sync_never_counts_a_return_twice_for_anyone(): void
    {
        $this->return([$this->salem, $this->khaled]);

        app(TirePoints::class)->syncAll();
        app(TirePoints::class)->syncAll();

        $this->assertSame(2, PointsLedgerEntry::query()->count());
        $this->assertSame(0, PointsUnmatched::query()->count());
    }

    public function test_changing_who_brought_it_back_moves_the_points(): void
    {
        $return = $this->return([$this->salem, $this->khaled]);
        $this->approveAll();
        $omar = Employee::factory()->create(['full_name' => 'عمر']);

        $this->edit($return, [$this->khaled, $omar]);

        $this->assertSame('خالد، عمر', $return->fresh()->returned_by);
        $this->assertSame([0, 2, 2], [$this->points($this->salem), $this->points($this->khaled), $this->points($omar)]);
        $this->assertSame(2, app(PointsService::class)->balance($this->khaled));
    }

    public function test_someone_taken_out_by_mistake_gets_the_points_again_when_put_back(): void
    {
        $return = $this->return([$this->salem, $this->khaled]);
        $this->approveAll();

        $this->edit($return, [$this->khaled]);
        $this->edit($return, [$this->khaled, $this->salem]);
        app(TirePoints::class)->syncAll();

        $this->assertSame([2, 2], [$this->points($this->salem), $this->points($this->khaled)]);
    }

    public function test_an_edit_does_not_bring_back_points_a_supervisor_refused(): void
    {
        $return = $this->return([$this->salem]);
        app(PointsService::class)->reject(PointsLedgerEntry::query()->sole(), $this->admin, 'لم يشارك');

        app(TireStock::class)->updateReturn($return, 20, 0, collect([$this->salem]), Carbon::parse('2027-01-03 15:00'));
        app(TirePoints::class)->syncAll();

        $this->assertSame(0, $this->points($this->salem));
    }

    public function test_deleting_a_return_takes_the_points_from_everyone(): void
    {
        $return = $this->return([$this->salem, $this->khaled]);
        $this->approveAll();

        app(TireStock::class)->deleteReturn($return);

        $this->assertSame([0, 0], [$this->points($this->salem), $this->points($this->khaled)]);
    }

    public function test_deleting_the_transfer_takes_back_the_points_of_its_returns(): void
    {
        $this->return([$this->salem]);
        $this->approveAll();

        app(TireStock::class)->deleteTransfer($this->transfer);

        $this->assertSame(0, $this->points($this->salem));
    }

    public function test_an_old_return_keeps_its_typed_name_until_employees_are_chosen(): void
    {
        $this->khaled->update(['user_id' => $this->admin->getKey()]);
        $return = $this->typedReturn('أبو سالم');
        $this->assertSame(2, $this->points($this->khaled));

        $this->edit($return, []);
        $this->assertSame('أبو سالم', $return->fresh()->returned_by);
        $this->assertSame(2, $this->points($this->khaled));

        $this->edit($return, [$this->salem]);
        $this->assertSame('سالم', $return->fresh()->returned_by);
        $this->assertSame([2, 0], [$this->points($this->salem), $this->points($this->khaled)]);
    }

    public function test_choosing_employees_settles_an_old_return_waiting_to_be_linked(): void
    {
        $return = $this->typedReturn('أبو سالم');

        $this->edit($return, [$this->salem]);

        $this->assertSame(PointsUnmatched::STATUS_RESOLVED, PointsUnmatched::query()->sole()->status);
        $this->assertSame(2, $this->points($this->salem));
    }

    public function test_the_edit_window_opens_with_those_chosen_and_changes_them(): void
    {
        $return = $this->return([$this->salem]);

        Livewire::actingAs($this->admin)
            ->test(ManageTireReturns::class)
            ->mountTableAction('edit', $return)
            ->assertSchemaStateSet(['employee_ids' => [$this->salem->getKey()]])
            ->setTableActionData(['employee_ids' => []])
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['employee_ids' => 'required'])
            ->setTableActionData(['employee_ids' => [$this->khaled->getKey()]])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertSame('خالد', $return->fresh()->returned_by);
    }

    public function test_many_names_fit_in_one_return(): void
    {
        $many = Employee::factory()->count(12)->create(['full_name' => str_repeat('اسم طويل ', 10)]);

        $return = $this->return($many->all());

        $this->assertSame(12, substr_count($return->fresh()->returned_by, '، ') + 1);
    }
}
