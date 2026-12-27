<?php

namespace Tests\Feature;

use App\Models\CoverAssignment;
use App\Models\Employee;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\WorkGroup;
use App\Services\CoverService;
use App\Services\GroupTransfers;
use App\Services\RosterApprover;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * Covers and transfers land on the rosters in use. On day 0 the groups أ، ب، ج، د، هـ are on day, off, rest, last night
 * and first night; each moves one step forward a day.
 */
class CoverAndTransferOnRosterTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    private function letter(string $letter): WorkGroup
    {
        return WorkGroup::query()->where('name', 'المجموعة '.$letter)->firstOrFail();
    }

    private function rosterOf(string $letter): Roster
    {
        return Roster::query()->where('work_group_id', $this->letter($letter)->getKey())->firstOrFail();
    }

    private function cover(string $name, string $letter, string $shift, int $offset, bool $anyway = false): CoverAssignment
    {
        return app(CoverService::class)->request(
            $this->employee($name),
            $this->letter($letter),
            $this->shift($shift),
            $this->start()->addDays($offset),
            'تغطية نقص',
            $this->admin,
            $anyway,
        );
    }

    private function transfer(string $name, string $letter, int $offset): void
    {
        app(GroupTransfers::class)->confirm(
            $this->employee($name),
            $this->letter($letter),
            $this->start()->addDays($offset),
            'نقل',
            false,
            $this->admin,
        );
    }

    /** @return array<int, string> The state of each day someone is on a roster, by day. */
    private function days(string $letter, string $name): array
    {
        $days = [];

        foreach (range(0, 4) as $offset) {
            $entry = $this->findEntry($this->rosterOf($letter), $name, $offset);

            if ($entry !== null) {
                $days[$offset] = $entry->shiftType->code ?? $entry->off_label;
            }
        }

        return $days;
    }

    public function test_an_approved_cover_is_on_the_published_roster_at_once(): void
    {
        $this->publishedRosters();

        app(CoverService::class)->approve($this->cover('موظف ج', 'أ', 'day', 0), $this->admin);

        $this->assertTrue($this->rosterOf('أ')->latestVersion()->isApproved());
        $this->assertSame(RosterEntry::STATUS_COVER, $this->entry($this->rosterOf('أ'), 'موظف ج')->status);
    }

    public function test_someone_resting_in_the_same_group_covers_a_shift_on_that_day(): void
    {
        $this->publishedRosters();

        app(CoverService::class)->approve($this->cover('موظف أ', 'أ', 'last_night', 4), $this->admin);

        $entries = $this->rosterOf('أ')->latestVersion()->entries()->whereDate('work_date', $this->date(4))->get();
        $this->assertCount(1, $entries);
        $this->assertSame(RosterEntry::STATUS_COVER, $entries[0]->status);
        $this->assertSame('last_night', $entries[0]->shiftType->code);
        $this->assertNull($entries[0]->off_label);
    }

    public function test_a_cover_in_the_same_group_is_refused_on_a_day_already_worked(): void
    {
        $this->publishedRosters();
        $cover = $this->cover('موظف أ', 'أ', 'last_night', 0);

        try {
            app(CoverService::class)->approve($cover, $this->admin);
            $this->fail('Two shifts were put on one day of the same roster.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('له نوبة', collect($exception->errors())->flatten()->implode(' '));
        }

        $this->assertSame(CoverAssignment::STATUS_REQUESTED, $cover->fresh()->status);
    }

    public function test_a_cover_goes_on_the_published_roster_when_a_draft_covers_the_day_too(): void
    {
        $group = $this->group('أ');
        $this->group('ج', 2);
        $draft = $this->generate($group);
        $published = $this->generate($group);
        app(RosterApprover::class)->approve($published->latestVersion(), $this->admin, 'اعتماد');

        app(CoverService::class)->approve($this->cover('موظف ج', 'أ', 'day', 0), $this->admin);

        $this->assertNull($this->findEntry($draft, 'موظف ج'));
        $this->assertNotNull($this->findEntry($published, 'موظف ج'));
    }

    public function test_a_transfer_puts_the_employee_on_the_new_groups_roster_from_its_date(): void
    {
        $this->publishedRosters();

        $this->transfer('موظف أ', 'ب', 3);

        $this->assertSame([0 => 'day', 1 => 'first_night', 2 => 'last_night'], $this->days('أ', 'موظف أ'));
        $this->assertSame([3 => 'last_night', 4 => 'راحة'], $this->days('ب', 'موظف أ'));
        $this->assertTrue($this->rosterOf('أ')->latestVersion()->isApproved());
        $this->assertTrue($this->rosterOf('ب')->latestVersion()->isApproved());
    }

    public function test_a_transfer_changes_a_draft_without_approving_it(): void
    {
        $this->draftRosters();

        $this->transfer('موظف أ', 'ب', 3);

        $this->assertSame([3 => 'last_night', 4 => 'راحة'], $this->days('ب', 'موظف أ'));
        $this->assertFalse($this->rosterOf('ب')->latestVersion()->isApproved());
        $this->assertSame(1, $this->rosterOf('ب')->versions()->count());
    }

    public function test_the_preview_shows_the_first_shift_the_new_group_would_give(): void
    {
        $this->publishedRosters();

        $preview = app(GroupTransfers::class)->preview($this->employee('موظف أ'), $this->letter('ب'), $this->start()->addDays(3));

        $this->assertSame($this->date(2).' 23:00', $preview['last_worked']);
        $this->assertSame($this->date(3).' 23:00', $preview['first_in_new_group']);
        $this->assertEquals(16.0, $preview['rest_hours']);
        $this->assertSame([], $preview['findings']);
    }

    public function test_a_transfer_is_refused_when_the_new_shift_leaves_too_little_rest(): void
    {
        $this->publishedRosters();

        // The last night of day 2 ends at 07:00 on day 3, when the day shift of group د starts.
        try {
            $this->transfer('موظف أ', 'د', 3);
            $this->fail('A day shift was given right after a last night.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rest', $exception->errors());
        }

        $this->assertSame([], $this->days('د', 'موظف أ'));
    }

    public function test_the_preview_lists_an_approved_leave_after_the_move(): void
    {
        $this->publishedRosters();
        $this->approveLeave($this->employee('موظف أ'), 'annual', 3, 3);

        $preview = app(GroupTransfers::class)->preview($this->employee('موظف أ'), $this->letter('ب'), $this->start()->addDays(3));

        $this->assertCount(1, $preview['leaves']);
        $this->assertStringContainsString('سنوية', $preview['leaves'][0]);
        // The shift on the day of the leave is not worked.
        $this->assertSame($this->date(6).' 07:00', $preview['first_in_new_group']);
    }

    public function test_an_employee_without_a_group_joins_the_rosters_too(): void
    {
        $this->publishedRosters();
        Employee::factory()->create(['full_name' => 'موظف جديد', 'status' => 'active', 'start_date' => null]);

        $this->transfer('موظف جديد', 'أ', 1);

        $this->assertSame([1 => 'first_night', 2 => 'last_night', 3 => 'راحة', 4 => 'إجازة شفت'], $this->days('أ', 'موظف جديد'));
    }

    public function test_the_day_of_an_entry_is_stored_once_per_person(): void
    {
        $roster = $this->generate($this->group('أ'));
        $entry = $this->entry($roster, 'موظف أ');

        $this->expectException(UniqueConstraintViolationException::class);

        RosterEntry::query()->create($entry->only(['roster_version_id', 'employee_id', 'work_date', 'shift_type_id', 'status', 'source']));
    }
}
