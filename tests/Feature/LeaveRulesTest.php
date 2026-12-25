<?php

namespace Tests\Feature;

use App\Filament\Resources\LeaveRequests\Pages\ManageLeaveRequests;
use App\Filament\Resources\LeaveTypes\Pages\ManageLeaveTypes;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Notifications\WorkforceNotification;
use App\Services\EmployeePortal;
use App\Services\LeaveAvailability;
use App\Services\LeaveRequests;
use App\Services\PatternAssignments;
use App\Services\RosterVersioner;
use App\Services\WorkforceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * Who decides each leave type, when the yearly days are credited, and what the employee sees of a leave.
 */
class LeaveRulesTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
        $this->supervisor = $this->userWithRole('supervisor');
    }

    private function request(Employee $employee, string $type): LeaveRequest
    {
        return app(LeaveRequests::class)->submit(
            $employee,
            LeaveType::query()->where('code', $type)->firstOrFail(),
            $this->start(),
            $this->start(),
            null,
            $this->admin,
        );
    }

    public function test_a_type_for_the_admin_is_not_decided_by_a_supervisor(): void
    {
        $request = $this->request(Employee::factory()->create(), 'bereavement');

        foreach (['approve' => null, 'reject' => 'سبب'] as $decision => $reason) {
            try {
                app(LeaveRequests::class)->{$decision}($request, $this->supervisor, $reason);
                $this->fail("A supervisor could {$decision} it.");
            } catch (ValidationException) {
                $this->assertSame(LeaveRequest::STATUS_REQUESTED, $request->fresh()->status);
            }
        }

        app(LeaveRequests::class)->approve($request, $this->admin);

        $this->assertSame(LeaveRequest::STATUS_APPROVED, $request->fresh()->status);
    }

    public function test_the_decision_buttons_follow_the_type(): void
    {
        $forAdmin = $this->request(Employee::factory()->create(), 'bereavement');
        $forSupervisor = $this->request(Employee::factory()->create(), 'casual');

        $this->actingAs($this->supervisor);

        Livewire::test(ManageLeaveRequests::class)
            ->assertTableActionHidden('approve', $forAdmin)
            ->assertTableActionHidden('reject', $forAdmin)
            ->assertTableActionVisible('approve', $forSupervisor);
    }

    public function test_the_approval_says_what_it_would_break_and_only_then_asks_for_a_reason(): void
    {
        $group = $this->group('أ');
        $group->update(['max_concurrent_leaves' => 1]);
        $first = $this->request($this->employee('موظف أ'), 'casual');
        $second = $this->request($this->member($group, 'موظف ثانٍ'), 'casual');

        Livewire::actingAs($this->admin)
            ->test(ManageLeaveRequests::class)
            ->mountTableAction('approve', $first)
            ->assertMountedActionModalSee('موظف أ')
            ->assertMountedActionModalDontSee('سبب الاستثناء')
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->mountTableAction('approve', $second)
            ->assertMountedActionModalSee([$second->starts_on->format('j/n').': عدد المجازين في المجموعة أ سيصبح 2 والحد 1.', 'سبب الاستثناء'])
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['exception_reason' => 'required']);

        $this->assertSame(LeaveRequest::STATUS_APPROVED, $first->fresh()->status);
        $this->assertSame(LeaveRequest::STATUS_REQUESTED, $second->fresh()->status);
    }

    public function test_a_leave_warns_about_a_minimum_only_on_the_day_the_group_works_that_shift(): void
    {
        app(PatternAssignments::class)->setMinimums($this->publishedRosters()[0]->group, [$this->shift('day')->getKey() => 1]);
        $request = app(LeaveRequests::class)->submit(
            $this->employee('موظف أ'),
            LeaveType::query()->where('code', 'casual')->firstOrFail(),
            $this->start(),
            $this->start()->addDays(4),
            null,
            $this->admin,
        );

        $this->assertSame([$this->date(0)], array_column(app(LeaveAvailability::class)->warnings($request), 'date'));
    }

    public function test_a_request_only_the_admin_decides_notifies_the_admin_alone(): void
    {
        Notification::fake();

        $this->request(Employee::factory()->create(), 'bereavement');

        Notification::assertSentTo($this->admin, WorkforceNotification::class);
        Notification::assertNotSentTo($this->supervisor, WorkforceNotification::class);
    }

    public function test_only_those_who_manage_the_settings_edit_a_leave_type(): void
    {
        $type = LeaveType::query()->where('code', 'casual')->firstOrFail();

        $this->actingAs($this->supervisor);
        Livewire::test(ManageLeaveTypes::class)->assertTableActionHidden('edit', $type);

        $this->actingAs($this->admin);
        Livewire::test(ManageLeaveTypes::class)->assertTableActionVisible('edit', $type);
    }

    public function test_the_yearly_days_are_credited_from_the_first_day_of_the_leave_year(): void
    {
        app(WorkforceSettings::class)->save(['leave_year_start' => '04-01']);
        Employee::factory()->create();

        $this->travelTo('2027-03-31 09:00');
        $this->artisan('leave:accrue-annual');
        $this->assertSame(['استحقاق سنة 2026'], LeaveLedgerEntry::query()->where('kind', LeaveLedgerEntry::KIND_ACCRUAL)->pluck('reason')->all());

        $this->travelTo('2027-04-01 09:00');
        $this->artisan('leave:accrue-annual');
        $this->assertSame(
            ['استحقاق سنة 2026', 'استحقاق سنة 2027'],
            LeaveLedgerEntry::query()->where('kind', LeaveLedgerEntry::KIND_ACCRUAL)->orderBy('id')->pluck('reason')->all(),
        );
    }

    public function test_the_employee_is_told_the_decision_in_arabic_with_the_type(): void
    {
        Notification::fake();
        $employee = Employee::factory()->create(['user_id' => $this->userWithRole('employee')->getKey()]);

        app(LeaveRequests::class)->approve($this->request($employee, 'casual'), $this->admin);

        Notification::assertSentTo($employee->user, WorkforceNotification::class, function (WorkforceNotification $notification): bool {
            $text = json_encode((array) $notification, JSON_UNESCAPED_UNICODE);

            return str_contains($text, 'معتمدة') && str_contains($text, 'عارضة') && ! str_contains($text, 'approved');
        });
    }

    public function test_the_portal_shows_the_published_schedule_only_with_the_leave_type_on_it(): void
    {
        $roster = $this->publishedRosters()[0];
        $employee = $this->employee('موظف أ');
        $this->approveLeave($employee, 'annual', 1, 1);
        $draft = app(RosterVersioner::class)->newDraft($roster, $this->admin, 'تعديل');
        $draft->entries()->whereDate('work_date', $this->date(2))->update(['shift_type_id' => null, 'status' => 'off', 'off_label' => 'راحة']);

        $schedule = app(EmployeePortal::class)->summary($employee, $this->start())['schedule'];

        $this->assertSame(['نهار', 'إجازة سنوية', 'آخر ليل', 'راحة', 'إجازة الدورة'], array_column($schedule, 'label'));
    }

    public function test_the_portal_does_not_show_a_schedule_that_was_never_approved(): void
    {
        $this->draftRosters();

        $this->assertSame([], app(EmployeePortal::class)->summary($this->employee('موظف أ'), $this->start())['schedule']);
    }
}
