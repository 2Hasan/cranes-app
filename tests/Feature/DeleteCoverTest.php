<?php

namespace Tests\Feature;

use App\Filament\Resources\CoverAssignments\Pages\ManageCoverAssignments;
use App\Models\AuditLog;
use App\Models\CallSign;
use App\Models\CallSignUsage;
use App\Models\CoverAssignment;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\WorkGroup;
use App\Services\CallSigns;
use App\Services\CoverService;
use App\Services\RosterVersioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * Deleting a cover takes it off the register and off the roster. On day 0 the groups أ، ب، ج، د، هـ are on day, off,
 * rest, last night and first night; each moves one step forward a day.
 */
class DeleteCoverTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    private function rosterOf(string $letter): Roster
    {
        return Roster::query()->whereHas('group', fn ($groups) => $groups->where('name', 'المجموعة '.$letter))->firstOrFail();
    }

    private function cover(string $name, string $letter, string $shift, int $offset, bool $approved = true): CoverAssignment
    {
        $service = app(CoverService::class);
        $cover = $service->request(
            $this->employee($name),
            WorkGroup::query()->where('name', 'المجموعة '.$letter)->firstOrFail(),
            $this->shift($shift),
            $this->start()->addDays($offset),
            'تغطية نقص',
            $this->admin,
        );

        return $approved ? $service->approve($cover, $this->admin) : $cover;
    }

    private function deleteFromPage(CoverAssignment $cover): void
    {
        Livewire::actingAs($this->admin)
            ->test(ManageCoverAssignments::class)
            ->callTableAction('delete', $cover)
            ->assertNotified('حُذفت التغطية');
    }

    public function test_a_request_is_deleted_from_the_register(): void
    {
        $this->publishedRosters();
        $cover = $this->cover('موظف ب', 'أ', 'day', 0, approved: false);

        $this->deleteFromPage($cover);

        $this->assertModelMissing($cover);
        $log = AuditLog::query()->where('action', 'cover.delete')->firstOrFail();
        $this->assertSame('موظف ب', $log->before['employee']);
        $this->assertSame($this->date(), $log->before['work_date']);
    }

    public function test_someone_from_another_group_is_off_the_published_roster_at_once(): void
    {
        $this->publishedRosters();
        $cover = $this->cover('موظف ب', 'أ', 'day', 0);
        $this->assertSame(RosterEntry::STATUS_COVER, $this->entry($this->rosterOf('أ'), 'موظف ب')->status);

        $this->deleteFromPage($cover);

        $this->assertModelMissing($cover);
        $this->assertNull($this->findEntry($this->rosterOf('أ'), 'موظف ب'));
        $this->assertNotNull($this->findEntry($this->rosterOf('أ'), 'موظف أ'));
        $this->assertSame(RosterVersion::STATUS_APPROVED, $this->rosterOf('أ')->latestVersion()->status);
    }

    public function test_someone_covering_in_their_own_group_is_back_on_the_day_off_they_had(): void
    {
        $this->publishedRosters();
        $cover = $this->cover('موظف ب', 'ب', 'day', 0);

        app(CoverService::class)->delete($cover, $this->admin);

        $entry = $this->entry($this->rosterOf('ب'), 'موظف ب');
        $this->assertSame([RosterEntry::STATUS_OFF, 'إجازة شفت', null, null, null], [
            $entry->status, $entry->off_label, $entry->shift_type_id, $entry->starts_at, $entry->call_sign_id,
        ]);
    }

    public function test_changes_that_wait_for_approval_lose_the_cover_too(): void
    {
        $this->publishedRosters();
        $cover = $this->cover('موظف ب', 'أ', 'day', 0);
        $draft = app(RosterVersioner::class)->newDraft($this->rosterOf('أ'), $this->admin, 'تعديل');

        app(CoverService::class)->delete($cover, $this->admin);

        $covers = RosterEntry::query()->where('status', RosterEntry::STATUS_COVER);
        $this->assertFalse($covers->clone()->where('roster_version_id', $draft->getKey())->exists());
        $this->assertFalse($covers->clone()->where('roster_version_id', $this->rosterOf('أ')->publishedVersion()->getKey())->exists());
        $this->assertFalse($draft->fresh()->isApproved());
    }

    public function test_a_cover_is_deleted_when_its_roster_is_gone(): void
    {
        $this->publishedRosters();
        $cover = $this->cover('موظف ب', 'أ', 'day', 0);
        app(RosterVersioner::class)->deletePeriod($this->rosterOf('أ'), $this->admin, 'إعادة');

        app(CoverService::class)->delete($cover, $this->admin);

        $this->assertModelMissing($cover);
    }

    public function test_the_call_sign_of_a_deleted_cover_does_not_count_as_used(): void
    {
        CallSign::query()->create(['code' => 'س1', 'sort_order' => 1, 'is_active' => true]);
        CallSign::query()->create(['code' => 'ش3', 'sort_order' => 2, 'is_active' => true]);
        $this->publishedRosters();
        $cover = $this->cover('موظف ب', 'أ', 'day', 0);
        app(CallSigns::class)->commitWorked($this->start()->addDay());
        $of = fn (string $name): bool => CallSignUsage::query()->where('employee_id', $this->employee($name)->getKey())->exists();
        $this->assertTrue($of('موظف ب'));

        app(CoverService::class)->delete($cover, $this->admin);

        $this->assertFalse($of('موظف ب'));
        $this->assertTrue($of('موظف أ'));
    }

    public function test_only_those_who_manage_covers_see_the_delete_button(): void
    {
        $this->publishedRosters();
        $cover = $this->cover('موظف ب', 'أ', 'day', 0);

        Livewire::actingAs($this->admin)
            ->test(ManageCoverAssignments::class)
            ->assertTableActionVisible('delete', $cover)
            ->mountTableAction('delete', $cover)
            ->assertMountedActionModalSee('ومن الجدول');

        $this->actingAs($this->userWithRole('employee'))
            ->get(ManageCoverAssignments::getUrl())
            ->assertForbidden();
    }
}
