<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Models\CoverAssignment;
use App\Models\DaySchedule;
use App\Models\Employee;
use App\Models\RosterEntry;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\CoverService;
use App\Services\GroupMembership;
use App\Services\PatternAssignments;
use App\Services\RosterGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DayStaffCoverTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-01-04';

    private WorkGroup $group;

    private User $user;

    private ShiftType $day;

    private ShiftType $firstNight;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['is_active' => true]);
        $this->day = ShiftType::query()->where('code', 'day')->firstOrFail();
        $this->firstNight = ShiftType::query()->where('code', 'first_night')->firstOrFail();

        $this->group = WorkGroup::factory()->create(['name' => 'المجموعة أ']);

        $pattern = app(PatternAssignments::class)->savePattern(null, 'يومي', [
            ['shift_type_id' => $this->day->getKey(), 'off_label' => null],
        ]);
        app(PatternAssignments::class)->assignGroup(
            $this->group,
            $pattern->versions()->firstOrFail(),
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START),
        );
    }

    private function dayStaff(string $start = '06:00:00', string $end = '07:30:00'): Employee
    {
        $employee = Employee::factory()->day()->create(['status' => EmployeeStatus::Active]);

        DaySchedule::query()->create([
            'employee_id' => $employee->getKey(),
            'starts_at' => $start,
            'ends_at' => $end,
            'working_weekdays' => [0, 1, 2, 3, 4, 5, 6],
        ]);

        return $employee->fresh();
    }

    public function test_a_cover_that_overlaps_the_day_schedule_is_refused(): void
    {
        $employee = $this->dayStaff();

        $this->expectException(ValidationException::class);

        app(CoverService::class)->request($employee, $this->group, $this->day, CarbonImmutable::parse(self::START), 'تغطية', $this->user);
    }

    public function test_a_cover_outside_the_day_schedule_is_accepted(): void
    {
        $employee = $this->dayStaff();

        $cover = app(CoverService::class)->request($employee, $this->group, $this->firstNight, CarbonImmutable::parse(self::START), 'تغطية', $this->user);

        $this->assertSame(CoverAssignment::STATUS_REQUESTED, $cover->status);
        $this->assertSame(8.0, (float) $cover->hours);
    }

    public function test_shift_staff_can_be_asked_to_cover(): void
    {
        $shiftWorker = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);

        $cover = app(CoverService::class)->request($shiftWorker, $this->group, $this->firstNight, CarbonImmutable::parse(self::START), 'تغطية', $this->user);

        $this->assertSame(CoverAssignment::STATUS_REQUESTED, $cover->status);
    }

    public function test_a_cover_that_clashes_with_the_roster_needs_confirmation(): void
    {
        $shiftWorker = Employee::factory()->create(['status' => EmployeeStatus::Active, 'work_type' => WorkType::Shift]);
        $day = CarbonImmutable::parse(self::START);

        app(GroupMembership::class)->assign($shiftWorker, $this->group, $day);
        app(RosterGenerator::class)->generate($this->group, $day, $day, $this->user);

        $service = app(CoverService::class);

        $this->assertNotEmpty($service->baseScheduleConflicts($shiftWorker, $this->day, $day));

        try {
            $service->request($shiftWorker, $this->group, $this->day, $day, 'تغطية', $this->user);

            $this->fail('A cover that clashes with the roster must need confirmation.');
        } catch (ValidationException) {
            $this->assertSame(0, CoverAssignment::query()->count());
        }

        $cover = $service->request($shiftWorker, $this->group, $this->day, $day, 'تغطية', $this->user, overBaseSchedule: true);

        $this->assertSame(CoverAssignment::STATUS_REQUESTED, $cover->status);
    }

    public function test_an_approved_cover_appears_on_the_roster_as_cover(): void
    {
        app(GroupMembership::class)->assign(Employee::factory()->create(), $this->group, CarbonImmutable::parse(self::START));

        $roster = app(RosterGenerator::class)->generate(
            $this->group,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START)->addDays(2),
            $this->user,
        );

        $employee = $this->dayStaff();
        $cover = app(CoverService::class)->request($employee, $this->group, $this->firstNight, CarbonImmutable::parse(self::START), 'تغطية نقص', $this->user);

        app(CoverService::class)->approve($cover, $this->user);

        $entry = RosterEntry::query()
            ->where('roster_version_id', $roster->latestVersion()->getKey())
            ->where('employee_id', $employee->getKey())
            ->firstOrFail();

        $this->assertSame(RosterEntry::STATUS_COVER, $entry->status);
        $this->assertSame($this->firstNight->getKey(), $entry->shift_type_id);
        $this->assertSame('approved', $cover->fresh()->status);
    }

    public function test_suggestions_put_the_least_covered_employee_first(): void
    {
        $busy = $this->dayStaff();
        $idle = $this->dayStaff();

        $earlier = app(CoverService::class)->request($busy, $this->group, $this->firstNight, CarbonImmutable::parse('2027-01-02'), 'سابق', $this->user);
        $earlier->update(['status' => CoverAssignment::STATUS_APPROVED]);

        $suggestions = app(CoverService::class)->suggestions($this->group, $this->firstNight, CarbonImmutable::parse(self::START));

        $this->assertSame($idle->getKey(), $suggestions->first()['employee']->getKey());
        $this->assertSame(1, $suggestions->last()['count']);
    }

    public function test_the_day_staff_and_cover_pages_open_for_a_supervisor(): void
    {
        $supervisor = User::factory()->create(['is_active' => true]);
        $supervisor->assignRole('supervisor');

        $this->actingAs($supervisor)->get('/admin/day-staff')->assertOk();
        $this->actingAs($supervisor)->get('/admin/cover-assignments')->assertOk();
    }

    public function test_suggestions_leave_out_anyone_who_conflicts(): void
    {
        $free = $this->dayStaff('16:00:00', '17:00:00');
        $clash = $this->dayStaff('07:00:00', '15:00:00');

        $ids = app(CoverService::class)->suggestions($this->group, $this->day, CarbonImmutable::parse(self::START))
            ->pluck('employee.id')
            ->all();

        $this->assertContains($free->getKey(), $ids);
        $this->assertNotContains($clash->getKey(), $ids);
    }
}
