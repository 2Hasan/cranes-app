<?php

namespace Tests\Feature;

use App\Filament\Resources\LeaveRequests\Pages\ManageLeaveRequests;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveType;
use App\Services\LeaveLedger;
use App\Services\LeaveStatement;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * Days of compensatory or extra leave added to a balance by hand, from the page of the leave requests.
 */
class LeaveCreditTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    private Employee $first;

    private Employee $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-04 08:00');
        $this->setUpRosters();
        $this->first = Employee::factory()->create(['full_name' => 'موظف أ']);
        $this->second = Employee::factory()->create(['full_name' => 'موظف ب']);
    }

    private function type(string $code): LeaveType
    {
        return LeaveType::query()->where('code', $code)->firstOrFail();
    }

    private function balance(Employee $employee, string $code): int
    {
        return app(LeaveLedger::class)->balance($employee, $this->type($code));
    }

    /** @param  array<string, mixed>  $data */
    private function add(array $data): Testable
    {
        return Livewire::actingAs($this->admin)
            ->test(ManageLeaveRequests::class)
            ->callTableAction('addBalance', data: [
                'employee_ids' => [$this->first->getKey()],
                'leave_type_id' => $this->type('compensatory')->getKey(),
                'direction' => 'add',
                'days' => 2,
                'reason' => 'عمل في العيد',
                ...$data,
            ]);
    }

    public function test_days_are_added_to_the_compensatory_balance_of_everyone_chosen(): void
    {
        $this->add(['employee_ids' => [$this->first->getKey(), $this->second->getKey()]])
            ->assertHasNoTableActionErrors()
            ->assertNotified('أُضيف الرصيد');

        $this->assertSame([2, 2], [$this->balance($this->first, 'compensatory'), $this->balance($this->second, 'compensatory')]);
        $this->assertSame([0, 0], [$this->balance($this->first, 'extra'), $this->balance($this->second, 'extra')]);
    }

    public function test_days_are_added_to_the_extra_balance(): void
    {
        $this->add(['leave_type_id' => $this->type('extra')->getKey(), 'days' => 3]);

        $this->assertSame([0, 3], [$this->balance($this->first, 'compensatory'), $this->balance($this->first, 'extra')]);
    }

    public function test_the_same_days_can_be_added_again(): void
    {
        $this->add([]);
        $this->add([]);

        $this->assertSame(4, $this->balance($this->first, 'compensatory'));
    }

    public function test_a_mistake_is_corrected_by_taking_days_off(): void
    {
        $this->add(['days' => 5]);
        $this->add(['days' => 3, 'direction' => 'deduct', 'reason' => 'تصحيح'])->assertNotified('خُصم الرصيد');

        $this->assertSame(2, $this->balance($this->first, 'compensatory'));

        $balance = collect(app(LeaveStatement::class)->build($this->first, CarbonImmutable::today())['balances'])->firstWhere('type', 'تعويضية');
        $this->assertSame(['type' => 'تعويضية', 'added' => 2, 'deducted' => 0, 'remaining' => 2], $balance);
    }

    public function test_the_reason_and_who_added_the_days_are_kept(): void
    {
        $this->add([]);

        $entry = LeaveLedgerEntry::query()->sole();
        $this->assertSame([LeaveLedgerEntry::KIND_ADJUSTMENT, 'عمل في العيد', $this->admin->getKey()], [$entry->kind, $entry->reason, $entry->created_by]);

        $log = AuditLog::query()->where('action', 'leave.adjust')->sole();
        $this->assertSame([$this->first->getKey(), 'عمل في العيد'], [$log->subject_id, $log->reason]);
    }

    public function test_only_the_compensatory_and_extra_leave_are_offered(): void
    {
        $this->add(['leave_type_id' => $this->type('annual')->getKey()])->assertHasTableActionErrors(['leave_type_id']);

        $this->assertSame(0, $this->balance($this->first, 'annual'));
    }

    public function test_an_employee_a_number_of_days_and_a_reason_are_required(): void
    {
        $this->add(['employee_ids' => [], 'days' => 0, 'reason' => ''])
            ->assertHasTableActionErrors(['employee_ids', 'days', 'reason']);

        $this->assertSame(0, LeaveLedgerEntry::query()->count());
    }

    public function test_a_leave_type_without_a_balance_takes_no_days(): void
    {
        $this->expectException(ValidationException::class);

        app(LeaveLedger::class)->adjust($this->first, $this->type('sick'), 1, 'خطأ', $this->admin);
    }
}
