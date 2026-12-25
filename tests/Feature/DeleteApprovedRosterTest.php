<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Filament\Resources\Rosters\RosterResource;
use App\Models\AuditLog;
use App\Models\CallSignUsage;
use App\Models\CoverAssignment;
use App\Models\DayNote;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\DayNotes;
use App\Services\GroupMembership;
use App\Services\LeaveRequests;
use App\Services\PatternAssignments;
use App\Services\RosterApprover;
use App\Services\RosterGenerator;
use App\Services\RosterVersioner;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class DeleteApprovedRosterTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-01-04';

    private const LATER = '2027-01-11';

    private User $admin;

    private ShiftType $day;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        $this->day = ShiftType::query()->where('code', 'day')->firstOrFail();
    }

    public function test_the_admin_deletes_the_approved_roster_of_every_group_and_no_other_period(): void
    {
        [$first, $second] = [$this->group('المجموعة أ'), $this->group('المجموعة ب')];
        $roster = $this->approved($first, self::START);
        $this->approved($second, self::START);
        $later = $this->approved($first, self::LATER);

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $roster->getKey()])
            ->callAction('deleteApproved', ['reason' => 'جدول تجربة'])
            ->assertHasNoActionErrors()
            ->assertRedirect(RosterResource::getUrl('index'));

        $this->assertSame([$later->getKey()], Roster::query()->pluck('id')->all());
        $this->assertSame([$later->getKey()], RosterVersion::query()->pluck('roster_id')->unique()->values()->all());
        $this->assertSame(
            0,
            RosterEntry::query()->whereDate('work_date', '<', self::LATER)->count() + CallSignUsage::query()->whereDate('work_date', '<', self::LATER)->count(),
        );

        $logs = AuditLog::query()->where('action', 'roster.delete_approved')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(['جدول تجربة'], $logs->pluck('reason')->unique()->all());
    }

    public function test_the_changes_waiting_on_an_approved_roster_are_deleted_with_it(): void
    {
        $roster = $this->approved($this->group('المجموعة أ'), self::START);
        app(RosterVersioner::class)->newDraft($roster, $this->admin, 'تعديل');

        app(RosterVersioner::class)->deletePeriod($roster, $this->admin, 'جدول تجربة');

        $this->assertSame(0, Roster::query()->count() + RosterVersion::query()->count() + RosterEntry::query()->count());
    }

    public function test_deleting_needs_a_reason(): void
    {
        $roster = $this->approved($this->group('المجموعة أ'), self::START);

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $roster->getKey()])
            ->callAction('deleteApproved', ['reason' => ''])
            ->assertHasActionErrors(['reason' => 'required']);

        $this->assertModelExists($roster);
    }

    public function test_someone_who_only_manages_rosters_cannot_delete_an_approved_one(): void
    {
        $roster = $this->approved($this->group('المجموعة أ'), self::START);
        $manager = User::factory()->create(['is_active' => true]);
        $manager->givePermissionTo('rosters.manage');

        Livewire::actingAs($manager)
            ->test(ViewRoster::class, ['record' => $roster->getKey()])
            ->assertActionHidden('deleteApproved');

        try {
            app(RosterVersioner::class)->deletePeriod($roster, $manager, 'سبب');
            $this->fail('Only the system admin deletes an approved roster.');
        } catch (ValidationException) {
            $this->assertModelExists($roster);
        }
    }

    public function test_a_draft_keeps_its_own_delete_button(): void
    {
        $roster = app(RosterGenerator::class)->generate($this->group('المجموعة أ'), CarbonImmutable::parse(self::START), CarbonImmutable::parse(self::START), $this->admin);

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $roster->getKey()])
            ->assertActionHidden('deleteApproved')
            ->assertActionVisible('deleteDraft');
    }

    public function test_leave_and_notes_stay_and_the_period_can_be_made_again_with_them(): void
    {
        $group = $this->group('المجموعة أ');
        $roster = $this->approved($group, self::START);
        $employee = Employee::query()->firstOrFail();
        $day = CarbonImmutable::parse(self::START);

        $leave = app(LeaveRequests::class)->submit($employee, LeaveType::query()->where('code', 'casual')->firstOrFail(), $day, $day, null, $this->admin);
        app(LeaveRequests::class)->approve($leave, $this->admin, 'استثناء');
        app(DayNotes::class)->write($day, [$employee->getKey()], 'نقل المطاط', $this->admin);

        app(RosterVersioner::class)->deletePeriod($roster, $this->admin, 'جدول تجربة');

        $this->assertSame(LeaveRequest::STATUS_APPROVED, $leave->fresh()->status);
        $this->assertSame(1, DayNote::query()->count());

        $again = $this->approved($group, self::START);

        $this->assertSame(
            RosterEntry::STATUS_LEAVE,
            RosterEntry::query()->where('roster_version_id', $again->latestVersion()->getKey())->where('employee_id', $employee->getKey())->value('status'),
        );
    }

    public function test_a_leave_can_still_be_cancelled_after_its_roster_is_deleted(): void
    {
        $roster = $this->approved($this->group('المجموعة أ'), self::START);
        $day = CarbonImmutable::parse(self::START);
        $leave = app(LeaveRequests::class)->submit(Employee::query()->firstOrFail(), LeaveType::query()->where('code', 'casual')->firstOrFail(), $day, $day, null, $this->admin);
        app(LeaveRequests::class)->approve($leave, $this->admin, 'استثناء');

        app(RosterVersioner::class)->deletePeriod($roster, $this->admin, 'جدول تجربة');
        app(LeaveRequests::class)->cancel($leave->fresh(), $this->admin, 'لم يأخذها');

        $this->assertSame(LeaveRequest::STATUS_CANCELLED, $leave->fresh()->status);
    }

    public function test_the_dialog_warns_about_approved_covers_that_a_new_roster_would_not_show(): void
    {
        $group = $this->group('المجموعة أ');
        $roster = $this->approved($group, self::START);

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $roster->getKey()])
            ->mountAction('deleteApproved')
            ->assertMountedActionModalSee('لا يمكن استرجاعه')
            ->assertMountedActionModalDontSee('تغطية معتمدة');

        CoverAssignment::query()->create([
            'employee_id' => Employee::query()->value('id'),
            'work_group_id' => $group->getKey(),
            'shift_type_id' => $this->day->getKey(),
            'work_date' => self::START,
            'hours' => 8,
            'reason' => 'نقص',
            'status' => CoverAssignment::STATUS_APPROVED,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $roster->getKey()])
            ->mountAction('deleteApproved')
            ->assertMountedActionModalSee('تغطية معتمدة: 1');
    }

    /** A group of two on the day shift every day. */
    private function group(string $name): WorkGroup
    {
        $group = WorkGroup::factory()->create(['name' => $name]);
        $start = CarbonImmutable::parse(self::START);
        $pattern = app(PatternAssignments::class)->savePattern(null, 'نمط '.$name, [['shift_type_id' => $this->day->getKey(), 'off_label' => null]]);

        app(PatternAssignments::class)->assignGroup($group, $pattern->versions()->firstOrFail(), $start, $start, $this->admin);

        foreach (range(1, 2) as $index) {
            app(GroupMembership::class)->assign(
                Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]),
                $group,
                $start,
            );
        }

        return $group;
    }

    private function approved(WorkGroup $group, string $from): Roster
    {
        $start = CarbonImmutable::parse($from);
        $roster = app(RosterGenerator::class)->generate($group, $start, $start->addDay(), $this->admin);
        app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin, 'اعتماد');

        return $roster;
    }
}
