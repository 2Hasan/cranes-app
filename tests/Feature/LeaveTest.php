<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\GroupMembership;
use App\Services\LeaveLedger;
use App\Services\LeaveRequests;
use App\Services\PatternAssignments;
use App\Services\RosterGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LeaveTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-01-04';

    private WorkGroup $group;

    private Employee $employee;

    private User $user;

    private LeaveType $annual;

    private LeaveType $casual;

    private LeaveType $sick;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['is_active' => true]);
        $this->annual = LeaveType::query()->where('code', 'annual')->firstOrFail();
        $this->casual = LeaveType::query()->where('code', 'casual')->firstOrFail();
        $this->sick = LeaveType::query()->where('code', 'sick')->firstOrFail();

        $this->group = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        $this->employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($this->employee, $this->group, CarbonImmutable::parse(self::START));
    }

    private function everydayPattern(): void
    {
        $day = ShiftType::query()->where('code', 'day')->firstOrFail();
        $pattern = app(PatternAssignments::class)->savePattern(null, 'يومي', [
            ['shift_type_id' => $day->getKey(), 'off_label' => null],
        ]);

        app(PatternAssignments::class)->assignGroup(
            $this->group,
            $pattern->versions()->firstOrFail(),
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START),
        );
    }

    private function leave(LeaveType $type, string $from, string $to, ?array $attachments = []): LeaveRequest
    {
        return app(LeaveRequests::class)->submit(
            $this->employee,
            $type,
            CarbonImmutable::parse($from),
            CarbonImmutable::parse($to),
            null,
            $this->user,
            $attachments,
        );
    }

    public function test_the_annual_accrual_is_credited_once_per_year(): void
    {
        $ledger = app(LeaveLedger::class);

        $this->assertNotNull($ledger->accrueAnnual($this->employee, $this->annual, 2027));
        $this->assertNull($ledger->accrueAnnual($this->employee, $this->annual, 2027));

        $this->assertSame(21, $ledger->balance($this->employee, $this->annual));
    }

    public function test_approving_a_balance_leave_deducts_its_days(): void
    {
        app(LeaveLedger::class)->accrueAnnual($this->employee, $this->annual, 2027);

        $request = app(LeaveRequests::class)->approve($this->leave($this->annual, '2027-02-01', '2027-02-03'), $this->user);

        $this->assertSame(LeaveRequest::STATUS_APPROVED, $request->status);
        $this->assertSame(18, app(LeaveLedger::class)->balance($this->employee, $this->annual));
    }

    public function test_a_leave_larger_than_the_balance_is_refused(): void
    {
        app(LeaveLedger::class)->accrueAnnual($this->employee, $this->annual, 2027);

        $this->expectException(ValidationException::class);

        app(LeaveRequests::class)->approve($this->leave($this->annual, '2027-02-01', '2027-03-05'), $this->user);
    }

    public function test_overlapping_active_requests_are_refused(): void
    {
        $this->leave($this->casual, '2027-02-01', '2027-02-03');

        $this->expectException(ValidationException::class);

        $this->leave($this->casual, '2027-02-03', '2027-02-05');
    }

    public function test_a_sick_leave_needs_an_attachment(): void
    {
        $this->expectException(ValidationException::class);

        $this->leave($this->sick, '2027-02-01', '2027-02-02');
    }

    public function test_approval_turns_scheduled_shifts_into_leave_and_keeps_the_shift(): void
    {
        $this->everydayPattern();
        $roster = app(RosterGenerator::class)->generate(
            $this->group,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START)->addDays(6),
            $this->user,
        );

        app(LeaveRequests::class)->approve($this->leave($this->casual, '2027-01-05', '2027-01-06'), $this->user);

        $version = $roster->latestVersion();
        $leaveEntry = RosterEntry::query()->where('roster_version_id', $version->getKey())->whereDate('work_date', '2027-01-05')->firstOrFail();

        $this->assertSame(RosterEntry::STATUS_LEAVE, $leaveEntry->status);
        $this->assertNotNull($leaveEntry->shift_type_id);
    }

    public function test_approval_on_an_approved_roster_creates_a_new_draft_with_the_leave(): void
    {
        $this->everydayPattern();
        $roster = app(RosterGenerator::class)->generate(
            $this->group,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START)->addDays(6),
            $this->user,
        );
        $roster->latestVersion()->update(['status' => RosterVersion::STATUS_APPROVED]);

        app(LeaveRequests::class)->approve($this->leave($this->casual, '2027-01-05', '2027-01-05'), $this->user);

        $latest = Roster::query()->findOrFail($roster->getKey())->latestVersion();

        $this->assertSame(2, $latest->version_no);
        $this->assertFalse($latest->isApproved());
        $this->assertSame(1, $latest->entries()->where('status', RosterEntry::STATUS_LEAVE)->count());
    }

    public function test_cancelling_an_approved_leave_gives_back_the_balance_and_the_shifts(): void
    {
        $this->everydayPattern();
        app(RosterGenerator::class)->generate(
            $this->group,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START)->addDays(6),
            $this->user,
        );
        app(LeaveLedger::class)->accrueAnnual($this->employee, $this->annual, 2027);

        $request = app(LeaveRequests::class)->approve($this->leave($this->annual, '2027-01-05', '2027-01-06'), $this->user);
        $this->assertSame(19, app(LeaveLedger::class)->balance($this->employee, $this->annual));

        app(LeaveRequests::class)->cancel($request, $this->user, 'تغيّر الظرف');

        $this->assertSame(21, app(LeaveLedger::class)->balance($this->employee, $this->annual));
        $this->assertSame(0, RosterEntry::query()->where('status', RosterEntry::STATUS_LEAVE)->count());
    }

    public function test_too_many_people_on_leave_needs_an_exception_reason(): void
    {
        $this->group->update(['max_concurrent_leaves' => 1]);

        $second = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($second, $this->group, CarbonImmutable::parse(self::START));

        app(LeaveRequests::class)->approve($this->leave($this->casual, '2027-02-01', '2027-02-02'), $this->user);

        $other = app(LeaveRequests::class)->submit(
            $second,
            $this->casual,
            CarbonImmutable::parse('2027-02-01'),
            CarbonImmutable::parse('2027-02-02'),
            null,
            $this->user,
        );

        try {
            app(LeaveRequests::class)->approve($other, $this->user);
            $this->fail('The approval passed without an exception reason.');
        } catch (ValidationException) {
        }

        $approved = app(LeaveRequests::class)->approve($other, $this->user, 'حالة طارئة');

        $this->assertSame(LeaveRequest::STATUS_APPROVED, $approved->status);
        $this->assertSame('حالة طارئة', $approved->exception_reason);
    }

    public function test_an_approved_leave_becomes_taken_after_its_last_day(): void
    {
        app(LeaveRequests::class)->approve($this->leave($this->casual, '2027-01-05', '2027-01-06'), $this->user);

        $changed = app(LeaveRequests::class)->markTakenDue(CarbonImmutable::parse('2027-01-08'));

        $this->assertSame(1, $changed);
        $this->assertSame(LeaveRequest::STATUS_TAKEN, LeaveRequest::query()->firstOrFail()->status);
    }

    public function test_the_leave_pages_open_for_an_admin(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $this->actingAs($admin)->get('/admin/leave-types')->assertOk();
        $this->actingAs($admin)->get('/admin/leave-requests')->assertOk();
    }
}
