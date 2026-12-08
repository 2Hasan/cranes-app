<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Models\CallSign;
use App\Models\CallSignSequence;
use App\Models\CallSignSequenceItem;
use App\Models\CallSignUsage;
use App\Models\Employee;
use App\Models\EmployeeCallSignPin;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\CallSigns;
use App\Services\GroupMembership;
use App\Services\PatternAssignments;
use App\Services\RosterApprover;
use App\Services\RosterGenerator;
use App\Services\RosterVersioner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CallSignRotationTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-01-04';

    private WorkGroup $group;

    private User $user;

    private CallSign $s1;

    private CallSign $sh2;

    private CallSign $s4;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['is_active' => true]);
        $this->s1 = CallSign::query()->create(['code' => 'س1', 'sort_order' => 1, 'is_active' => true]);
        $this->sh2 = CallSign::query()->create(['code' => 'ش2', 'sort_order' => 2, 'is_active' => true]);
        $this->s4 = CallSign::query()->create(['code' => 'س4', 'sort_order' => 3, 'is_active' => true]);

        $this->group = WorkGroup::factory()->create(['name' => 'المجموعة أ']);

        $sequence = CallSignSequence::query()->create(['work_group_id' => $this->group->getKey()]);

        foreach ([$this->s1, $this->sh2, $this->s4] as $position => $sign) {
            CallSignSequenceItem::query()->create([
                'call_sign_sequence_id' => $sequence->getKey(),
                'call_sign_id' => $sign->getKey(),
                'position' => $position + 1,
            ]);
        }

        $day = ShiftType::query()->where('code', 'day')->firstOrFail();
        $first = ShiftType::query()->where('code', 'first_night')->firstOrFail();
        $last = ShiftType::query()->where('code', 'last_night')->firstOrFail();

        // Days with a rest day between shifts, so every approval passes the rest rules.
        $pattern = app(PatternAssignments::class)->savePattern(null, 'نهار راحة أول راحة آخر راحة', [
            ['shift_type_id' => $day->getKey(), 'off_label' => null],
            ['shift_type_id' => null, 'off_label' => 'راحة'],
            ['shift_type_id' => $first->getKey(), 'off_label' => null],
            ['shift_type_id' => null, 'off_label' => 'راحة'],
            ['shift_type_id' => $last->getKey(), 'off_label' => null],
            ['shift_type_id' => null, 'off_label' => 'راحة'],
        ]);

        app(PatternAssignments::class)->assignGroup(
            $this->group,
            $pattern->versions()->firstOrFail(),
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START),
        );

        $this->employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($this->employee, $this->group, CarbonImmutable::parse(self::START));
    }

    /** Six days: day on 01-04, first night on 01-06, last night on 01-08. */
    private function draft(): Roster
    {
        return app(RosterGenerator::class)->generate(
            $this->group,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START)->addDays(5),
            $this->user,
        );
    }

    /** @return list<int|null> */
    private function signsOf(RosterVersion $version): array
    {
        return RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->working()
            ->orderBy('starts_at')
            ->pluck('call_sign_id')
            ->all();
    }

    public function test_the_signs_follow_the_sequence_in_worked_order_and_off_days_get_none(): void
    {
        $version = $this->draft()->latestVersion();

        $this->assertSame([$this->s1->getKey(), $this->sh2->getKey(), $this->s4->getKey()], $this->signsOf($version));
        $this->assertNull(RosterEntry::query()->where('roster_version_id', $version->getKey())->whereDate('work_date', '2027-01-05')->value('call_sign_id'));
    }

    public function test_a_sign_is_used_up_only_after_the_shift_has_ended(): void
    {
        $this->draft();

        $this->assertSame(0, app(CallSigns::class)->commitWorked(CarbonImmutable::parse('2027-01-04 12:00')));
        $this->assertSame(1, app(CallSigns::class)->commitWorked(CarbonImmutable::parse('2027-01-04 16:00')));
        $this->assertSame(1, CallSignUsage::query()->count());
    }

    public function test_committing_twice_never_counts_a_shift_twice(): void
    {
        $this->draft();

        app(CallSigns::class)->commitWorked(CarbonImmutable::parse('2027-01-09 12:00'));
        app(CallSigns::class)->commitWorked(CarbonImmutable::parse('2027-01-09 12:00'));

        $this->assertSame(3, CallSignUsage::query()->count());
    }

    public function test_replanning_a_draft_without_committing_does_not_advance_the_rotation(): void
    {
        $version = $this->draft()->latestVersion();
        $before = $this->signsOf($version);

        app(CallSigns::class)->plan($version);
        app(CallSigns::class)->plan($version);

        $this->assertSame($before, $this->signsOf($version));
        $this->assertSame(0, CallSignUsage::query()->count());
    }

    public function test_a_new_draft_continues_from_the_last_committed_sign(): void
    {
        $roster = $this->draft();
        app(RosterApprover::class)->approve($roster->latestVersion(), $this->user);

        app(CallSigns::class)->commitWorked(CarbonImmutable::parse('2027-01-04 16:00'));

        $draft = app(RosterVersioner::class)->newDraft($roster->fresh(), $this->user, 'تعديل بعد الاعتماد');

        $this->assertSame([$this->s1->getKey(), $this->sh2->getKey(), $this->s4->getKey()], $this->signsOf($draft));
    }

    public function test_a_pinned_employee_keeps_the_pinned_sign_and_the_rotation_does_not_move(): void
    {
        EmployeeCallSignPin::query()->create([
            'employee_id' => $this->employee->getKey(),
            'call_sign_id' => $this->s4->getKey(),
            'enabled' => true,
        ]);

        $version = $this->draft()->latestVersion();

        $this->assertSame([$this->s4->getKey(), $this->s4->getKey(), $this->s4->getKey()], $this->signsOf($version));
    }

    public function test_the_duplicate_rule_refuses_the_same_sign_on_overlapping_shifts(): void
    {
        $other = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($other, $this->group, CarbonImmutable::parse(self::START));

        $version = $this->draft()->latestVersion();

        $theirs = RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->where('employee_id', $other->getKey())
            ->whereDate('work_date', '2027-01-04')
            ->firstOrFail();

        $this->expectException(ValidationException::class);

        app(CallSigns::class)->setManual($theirs, $this->s1, $this->user, 'تغيير يدوي');
    }

    public function test_the_planner_gives_two_overlapping_shifts_different_signs_when_the_duplicate_rule_is_on(): void
    {
        $other = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($other, $this->group, CarbonImmutable::parse(self::START));

        $version = $this->draft()->latestVersion();

        $signsOnFirstDay = RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->working()
            ->whereDate('work_date', self::START)
            ->pluck('call_sign_id')
            ->all();

        $this->assertCount(2, $signsOnFirstDay);
        $this->assertCount(2, array_unique($signsOnFirstDay));
    }

    public function test_a_manual_change_is_logged_with_its_reason(): void
    {
        $version = $this->draft()->latestVersion();
        $entry = RosterEntry::query()->where('roster_version_id', $version->getKey())->whereDate('work_date', '2027-01-06')->firstOrFail();

        app(CallSigns::class)->setManual($entry, $this->s4, $this->user, 'طلب المشرف');

        $this->assertDatabaseHas('audit_logs', ['action' => 'call_sign.change', 'reason' => 'طلب المشرف']);
    }

    public function test_the_call_sign_pages_open_for_a_supervisor_and_the_commit_command_runs(): void
    {
        $supervisor = User::factory()->create(['is_active' => true]);
        $supervisor->assignRole('supervisor');

        $this->actingAs($supervisor)->get('/admin/call-signs')->assertOk();
        $this->actingAs($supervisor)->get('/admin/call-sign-sequences')->assertOk();

        $this->draft();

        $this->artisan('call-signs:commit')->assertSuccessful();
    }

    public function test_the_history_lists_every_committed_usage_of_the_employee(): void
    {
        $this->draft();
        app(CallSigns::class)->commitWorked(CarbonImmutable::parse('2027-01-09 12:00'));

        $history = app(CallSigns::class)->history($this->employee->getKey());

        $this->assertCount(3, $history);
        $this->assertEqualsCanonicalizing(
            [$this->s1->getKey(), $this->sh2->getKey(), $this->s4->getKey()],
            $history->pluck('call_sign_id')->all(),
        );
    }
}
