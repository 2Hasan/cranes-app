<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Keeps rosters and leave in step. Approving a leave turns the employee's scheduled shifts into leave and keeps
 * the planned shift on each entry. Cancelling puts the shifts back after a rest-rule check.
 * Approved rosters are never edited in place: a new draft version is made first.
 */
class LeaveRosterSync
{
    public function __construct(
        private RosterVersioner $versioner,
        private RosterChecker $checker,
        private RestRuleEngine $rules,
    ) {}

    public function apply(LeaveRequest $request, User $by): void
    {
        foreach ($this->targets($request, $by) as $version) {
            RosterEntry::query()
                ->where('roster_version_id', $version->getKey())
                ->where('employee_id', $request->employee_id)
                ->whereBetween('work_date', [$request->starts_on->toDateString(), $request->ends_on->toDateString()])
                ->where('status', RosterEntry::STATUS_SCHEDULED)
                ->update(['status' => RosterEntry::STATUS_LEAVE]);
        }
    }

    public function release(LeaveRequest $request, User $by): void
    {
        foreach ($this->targets($request, $by) as $version) {
            RosterEntry::query()
                ->where('roster_version_id', $version->getKey())
                ->where('employee_id', $request->employee_id)
                ->whereBetween('work_date', [$request->starts_on->toDateString(), $request->ends_on->toDateString()])
                ->where('status', RosterEntry::STATUS_LEAVE)
                ->update(['status' => RosterEntry::STATUS_SCHEDULED]);

            $entries = RosterEntry::query()
                ->where('roster_version_id', $version->getKey())
                ->where('employee_id', $request->employee_id)
                ->working()
                ->with(['employee', 'shiftType'])
                ->get();

            $blocks = collect($this->rules->check($entries->map(fn (RosterEntry $entry): array => [
                'start' => $entry->starts_at,
                'end' => $entry->ends_at,
                'code' => $entry->shiftType->code,
                'label' => $entry->shiftType->name,
                'date' => $entry->work_date->toDateString(),
            ])->all()))->where('severity', RestRuleEngine::SEVERITY_BLOCK)->pluck('message')->all();

            if ($blocks !== []) {
                throw ValidationException::withMessages(['rest' => $blocks]);
            }
        }
    }

    /**
     * The version each affected roster should be changed in: the latest one if it is a draft,
     * or a new draft when the latest is approved.
     *
     * @return Collection<int, RosterVersion>
     */
    private function targets(LeaveRequest $request, User $by): Collection
    {
        $from = CarbonImmutable::instance($request->starts_on)->toDateString();
        $to = CarbonImmutable::instance($request->ends_on)->toDateString();

        $rosters = Roster::query()
            ->whereHas('versions.entries', fn ($entries) => $entries
                ->where('employee_id', $request->employee_id)
                ->whereBetween('work_date', [$from, $to]))
            ->get();

        return $rosters->map(function (Roster $roster) use ($by): RosterVersion {
            $latest = $roster->latestVersion();

            if (! $latest->isApproved()) {
                return $latest;
            }

            return $this->versioner->newDraft($roster, $by, 'إجازة معتمدة للموظف');
        });
    }
}
