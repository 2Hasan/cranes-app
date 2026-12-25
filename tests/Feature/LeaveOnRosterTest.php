<?php

namespace Tests\Feature;

use App\Models\CallSign;
use App\Models\CallSignUsage;
use App\Models\LeaveRequest;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Services\CallSigns;
use App\Services\LeaveRequests;
use App\Services\RosterApprover;
use App\Services\RosterEditor;
use App\Services\RosterVersioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * A leave decided after the roster was approved. «موظف أ» is on day, first night, last night, rest, then the off day.
 */
class LeaveOnRosterTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();

        foreach (['س1', 'ش2', 'س3'] as $order => $code) {
            CallSign::query()->create(['code' => $code, 'sort_order' => $order + 1, 'is_active' => true]);
        }
    }

    /** @return list<string> The status of each day of a version, in order. */
    private function statuses(RosterVersion $version): array
    {
        return RosterEntry::query()->where('roster_version_id', $version->getKey())->orderBy('work_date')->pluck('status')->all();
    }

    private function published(Roster $roster): RosterVersion
    {
        return $roster->versions()->where('status', RosterVersion::STATUS_APPROVED)->orderByDesc('version_no')->firstOrFail();
    }

    public function test_a_leave_approved_after_the_roster_is_on_the_published_roster_at_once(): void
    {
        $roster = $this->publishedRosters()[0];
        $original = $roster->latestVersion();

        $this->approveLeave($this->employee('موظف أ'), 'annual', 0, 1);

        $this->assertTrue($roster->latestVersion()->isApproved());
        $this->assertSame(['leave', 'leave', 'scheduled', 'off', 'off'], $this->statuses($roster->latestVersion()));
        $this->assertSame(['scheduled', 'scheduled', 'scheduled', 'off', 'off'], $this->statuses($original));
    }

    public function test_a_draft_waiting_for_approval_gets_the_leave_too_and_keeps_waiting(): void
    {
        $roster = $this->publishedRosters()[0];
        $draft = app(RosterVersioner::class)->newDraft($roster, $this->admin, 'تعديل');
        app(RosterEditor::class)->setShift($this->entry($roster, 'موظف أ', 2), null);

        $this->approveLeave($this->employee('موظف أ'), 'annual', 0, 0);

        $this->assertTrue($roster->latestVersion()->is($draft));
        $this->assertFalse($roster->latestVersion()->isApproved());
        $this->assertSame(['leave', 'scheduled', 'off', 'off', 'off'], $this->statuses($draft));
        $this->assertSame(['leave', 'scheduled', 'scheduled', 'off', 'off'], $this->statuses($this->published($roster)));
    }

    public function test_the_other_shifts_keep_their_call_signs(): void
    {
        $roster = $this->publishedRosters()[0];
        $sign = CallSign::query()->where('is_active', true)->orderByDesc('sort_order')->orderByDesc('id')->value('id');
        $this->entry($roster, 'موظف أ', 2)->update(['call_sign_id' => $sign]);

        $this->approveLeave($this->employee('موظف أ'), 'annual', 0, 0);

        $this->assertSame($sign, $this->entry($roster, 'موظف أ', 2)->call_sign_id);
    }

    public function test_a_leave_on_days_off_makes_no_new_version(): void
    {
        $roster = $this->publishedRosters()[0];

        $this->approveLeave($this->employee('موظف أ'), 'annual', 3, 4);

        $this->assertSame(1, $roster->versions()->count());
    }

    public function test_cancelling_the_leave_puts_the_shifts_back_on_the_published_roster(): void
    {
        $roster = $this->publishedRosters()[0];
        $leave = $this->approveLeave($this->employee('موظف أ'), 'annual', 0, 1);

        app(LeaveRequests::class)->cancel($leave, $this->admin, 'تغيّر الظرف');

        $this->assertTrue($roster->latestVersion()->isApproved());
        $this->assertSame(['scheduled', 'scheduled', 'scheduled', 'off', 'off'], $this->statuses($roster->latestVersion()));
    }

    public function test_cancelling_is_refused_when_the_shift_would_leave_too_little_rest(): void
    {
        $roster = $this->publishedRosters()[0];
        $leave = $this->approveLeave($this->employee('موظف أ'), 'annual', 1, 1);

        $draft = app(RosterVersioner::class)->newDraft($roster, $this->admin, 'تعديل');
        app(RosterEditor::class)->setShift($this->entry($roster, 'موظف أ', 0), $this->shift('last_night'));
        app(RosterApprover::class)->approve($draft, $this->admin, 'اعتماد');

        try {
            app(LeaveRequests::class)->cancel($leave, $this->admin, 'تغيّر الظرف');
            $this->fail('The shift came back eight hours after a night shift.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rest', $exception->errors());
        }

        $this->assertSame(LeaveRequest::STATUS_APPROVED, $leave->fresh()->status);
        $this->assertTrue($roster->latestVersion()->is($draft));
    }

    public function test_a_shift_turned_into_leave_is_not_counted_as_worked(): void
    {
        $this->publishedRosters();
        $employee = $this->employee('موظف أ');
        $this->approveLeave($employee, 'annual', 0, 0);

        app(CallSigns::class)->commitWorked($this->start()->addDay()->setTime(8, 0));

        $this->assertSame(0, CallSignUsage::query()->where('employee_id', $employee->getKey())->count());
    }
}
