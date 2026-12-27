<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Keeps rosters and leave in step. Approving a leave turns the employee's scheduled shifts into leave and keeps
 * the planned shift on each entry. Cancelling puts the shifts back after a rest-rule check.
 * Approved rosters are never edited in place: they get a new version, approved with the decision on the leave.
 */
class LeaveRosterSync
{
    public function __construct(
        private RosterVersioner $versioner,
        private RosterChecker $checker,
        private RestRuleEngine $rules,
        private CallSigns $callSigns,
    ) {}

    public function apply(LeaveRequest $request, User $by): void
    {
        foreach ($this->rosters($request) as $roster) {
            $this->versioner->amend(
                $roster,
                $by,
                "إجازة معتمدة: {$request->employee->full_name}",
                affects: fn (RosterVersion $version): bool => $this->entries($version, $request, RosterEntry::STATUS_SCHEDULED)->exists(),
                change: fn (RosterVersion $version): int => $this->entries($version, $request, RosterEntry::STATUS_SCHEDULED)
                    ->update(['status' => RosterEntry::STATUS_LEAVE]),
            );
        }
    }

    public function release(LeaveRequest $request, User $by): void
    {
        foreach ($this->rosters($request) as $roster) {
            $this->versioner->amend(
                $roster,
                $by,
                "إلغاء إجازة: {$request->employee->full_name}",
                affects: fn (RosterVersion $version): bool => $this->entries($version, $request, RosterEntry::STATUS_LEAVE)->exists(),
                change: function (RosterVersion $version) use ($request): void {
                    $returning = $this->entries($version, $request, RosterEntry::STATUS_LEAVE)->get();
                    $this->entries($version, $request, RosterEntry::STATUS_LEAVE)->update(['status' => RosterEntry::STATUS_SCHEDULED]);
                    $this->refuseShortRest($version, $request);

                    // Their call signs may have been given to others while they were away.
                    $returning->each(fn (RosterEntry $entry) => $this->callSigns->avoidClash($entry->refresh(), keeps: true));
                },
            );
        }
    }

    /** @return Builder<RosterEntry> The employee's entries of one status on the days of the leave. */
    private function entries(RosterVersion $version, LeaveRequest $request, string $status): Builder
    {
        return RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->where('employee_id', $request->employee_id)
            ->whereBetween('work_date', [$request->starts_on->toDateString(), $request->ends_on->toDateString()])
            ->where('status', $status);
    }

    private function refuseShortRest(RosterVersion $version, LeaveRequest $request): void
    {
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

    /** @return Collection<int, Roster> The rosters the employee is on during the leave. */
    private function rosters(LeaveRequest $request): Collection
    {
        $from = CarbonImmutable::instance($request->starts_on)->toDateString();
        $to = CarbonImmutable::instance($request->ends_on)->toDateString();

        return Roster::query()
            ->whereHas('versions.entries', fn ($entries) => $entries
                ->where('employee_id', $request->employee_id)
                ->whereBetween('work_date', [$from, $to]))
            ->get();
    }
}
