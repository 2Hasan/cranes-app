<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\Pattern;
use App\Models\PatternVersion;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\GroupMembership;
use App\Services\PatternAssignments;
use App\Services\PatternResolver;
use App\Services\RosterChecker;
use App\Services\RosterEditor;
use App\Services\RosterGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RosterEngineTest extends TestCase
{
    use RefreshDatabase;

    private const START = '2027-01-04';

    private ShiftType $day;

    private ShiftType $firstNight;

    private ShiftType $lastNight;

    private WorkGroup $group;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->day = ShiftType::query()->where('code', 'day')->firstOrFail();
        $this->firstNight = ShiftType::query()->where('code', 'first_night')->firstOrFail();
        $this->lastNight = ShiftType::query()->where('code', 'last_night')->firstOrFail();

        $this->group = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        $this->employee = Employee::factory()->create(['status' => EmployeeStatus::Active]);
        app(GroupMembership::class)->assign($this->employee, $this->group, CarbonImmutable::parse(self::START));
    }

    /** @param  list<ShiftType|null>  $cycle  Null means a day off. */
    private function groupPattern(array $cycle, string $name = '2-2'): PatternVersion
    {
        $steps = array_map(fn (?ShiftType $shift): array => [
            'shift_type_id' => $shift?->getKey(),
            'off_label' => 'راحة',
        ], $cycle);

        $pattern = app(PatternAssignments::class)->savePattern(null, $name, $steps);

        $version = $pattern->versions()->firstOrFail();

        app(PatternAssignments::class)->assignGroup(
            $this->group,
            $version,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START),
        );

        return $version;
    }

    private function generate(int $days): Roster
    {
        return app(RosterGenerator::class)->generate(
            $this->group,
            CarbonImmutable::parse(self::START),
            CarbonImmutable::parse(self::START)->addDays($days - 1),
        );
    }

    private function entryOn(RosterVersion $version, string $date): RosterEntry
    {
        return RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->where('employee_id', $this->employee->getKey())
            ->whereDate('work_date', $date)
            ->firstOrFail();
    }

    public function test_the_pattern_cycle_starts_on_the_anchor_date_and_wraps_before_it(): void
    {
        $version = $this->groupPattern([$this->day, $this->day, null, null]);
        $resolver = app(PatternResolver::class);
        $cycle = ['version' => $version->load('steps'), 'anchor' => CarbonImmutable::parse(self::START)];

        $this->assertSame($this->day->getKey(), $resolver->stepOn(CarbonImmutable::parse('2027-01-04'), $cycle)->shift_type_id);
        $this->assertSame($this->day->getKey(), $resolver->stepOn(CarbonImmutable::parse('2027-01-05'), $cycle)->shift_type_id);
        $this->assertTrue($resolver->stepOn(CarbonImmutable::parse('2027-01-06'), $cycle)->isOff());
        $this->assertSame($this->day->getKey(), $resolver->stepOn(CarbonImmutable::parse('2027-01-08'), $cycle)->shift_type_id);
        $this->assertTrue($resolver->stepOn(CarbonImmutable::parse('2027-01-03'), $cycle)->isOff());
    }

    public function test_generation_writes_one_entry_per_day_with_the_right_times(): void
    {
        $this->groupPattern([$this->day, null]);

        $roster = $this->generate(4);
        $version = $roster->latestVersion();

        $this->assertSame(4, $version->entries()->count());

        $working = $this->entryOn($version, '2027-01-04');
        $this->assertSame(RosterEntry::STATUS_SCHEDULED, $working->status);
        $this->assertSame('2027-01-04 07:00:00', $working->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-04 15:00:00', $working->ends_at->format('Y-m-d H:i:s'));

        $this->assertSame(RosterEntry::STATUS_OFF, $this->entryOn($version, '2027-01-05')->status);
    }

    public function test_a_shift_across_midnight_ends_the_next_morning(): void
    {
        $this->groupPattern([$this->lastNight]);

        $version = $this->generate(1)->latestVersion();
        $entry = $this->entryOn($version, '2027-01-04');

        $this->assertSame('2027-01-04 23:00:00', $entry->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-05 07:00:00', $entry->ends_at->format('Y-m-d H:i:s'));
    }

    public function test_a_personal_override_wins_over_the_group_pattern_from_its_date(): void
    {
        $this->groupPattern([$this->day]);

        $overridePattern = app(PatternAssignments::class)->savePattern(null, 'ليل فقط', [
            ['shift_type_id' => $this->firstNight->getKey(), 'off_label' => null],
        ]);

        app(PatternAssignments::class)->assignEmployee(
            $this->employee,
            $overridePattern->versions()->firstOrFail(),
            CarbonImmutable::parse('2027-01-06'),
            CarbonImmutable::parse('2027-01-06'),
        );

        $version = $this->generate(4)->latestVersion();

        $this->assertSame($this->day->getKey(), $this->entryOn($version, '2027-01-05')->shift_type_id);
        $this->assertSame($this->firstNight->getKey(), $this->entryOn($version, '2027-01-06')->shift_type_id);
    }

    public function test_last_night_followed_by_day_is_blocked_by_rest_and_by_the_forbidden_transition(): void
    {
        $this->groupPattern([$this->lastNight, $this->day]);

        $version = $this->generate(2)->latestVersion();
        $findings = app(RosterChecker::class)->check($version)['findings'];

        $types = collect($findings)->where('severity', 'block')->pluck('type')->all();

        $this->assertContains('rest', $types);
        $this->assertContains('forbidden_transition', $types);
    }

    public function test_seven_consecutive_working_days_give_a_warning_not_a_block(): void
    {
        $this->groupPattern([$this->day]);

        $version = $this->generate(7)->latestVersion();
        $findings = app(RosterChecker::class)->check($version)['findings'];

        $warnings = collect($findings)->where('type', 'consecutive_days');

        $this->assertCount(1, $warnings);
        $this->assertSame('warning', $warnings->first()['severity']);
    }

    public function test_an_edit_that_breaks_rest_is_refused_and_rolled_back(): void
    {
        $this->groupPattern([$this->day, null, null]);

        $version = $this->generate(3)->latestVersion();
        $editor = app(RosterEditor::class);

        $editor->setShift($this->entryOn($version, '2027-01-05'), $this->lastNight);

        try {
            $editor->setShift($this->entryOn($version, '2027-01-06'), $this->day);
            $this->fail('A blocking edit was saved.');
        } catch (ValidationException) {
        }

        $this->assertSame(RosterEntry::STATUS_OFF, $this->entryOn($version, '2027-01-06')->status);
    }

    public function test_an_approved_version_cannot_be_edited_in_place(): void
    {
        $this->groupPattern([$this->day, null]);

        $version = $this->generate(2)->latestVersion();
        $version->update(['status' => RosterVersion::STATUS_APPROVED]);

        $this->expectException(ValidationException::class);

        app(RosterEditor::class)->setShift($this->entryOn($version, '2027-01-05'), $this->day);
    }

    public function test_the_roster_pages_open_for_a_supervisor(): void
    {
        $this->groupPattern([$this->day, null]);
        $roster = $this->generate(2);

        $supervisor = User::factory()->create(['is_active' => true]);
        $supervisor->assignRole('supervisor');

        $this->actingAs($supervisor)->get('/admin/shift-types')->assertOk();
        $this->actingAs($supervisor)->get('/admin/patterns')->assertOk();
        $this->actingAs($supervisor)->get('/admin/rosters')->assertOk();
        $this->actingAs($supervisor)->get('/admin/rosters/'.$roster->getKey())->assertOk();
    }

    public function test_editing_a_pattern_in_use_creates_a_new_version_and_keeps_the_old_steps(): void
    {
        $version = $this->groupPattern([$this->day, null]);
        $pattern = Pattern::query()->findOrFail($version->pattern_id);

        app(PatternAssignments::class)->savePattern($pattern, '2-2', [
            ['shift_type_id' => $this->firstNight->getKey(), 'off_label' => null],
        ]);

        $this->assertSame(2, $pattern->versions()->count());
        $this->assertSame(2, $version->steps()->count());
        $this->assertSame(1, $pattern->versions()->orderByDesc('version_no')->firstOrFail()->steps()->count());
    }
}
