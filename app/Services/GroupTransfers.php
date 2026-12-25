<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeePatternOverride;
use App\Models\GroupPattern;
use App\Models\GroupTransfer;
use App\Models\LeaveRequest;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Smart transfer: a preview of what the move affects, then a single transaction that moves the employee
 * from a future date and updates the future roster entries.
 */
class GroupTransfers
{
    public function __construct(
        private GroupMembership $membership,
        private RestRuleEngine $rules,
        private RosterVersioner $versioner,
        private RosterGenerator $generator,
        private AuditLogger $audit,
    ) {}

    /**
     * @return array{
     *     from: ?string, to: string, effective_on: string,
     *     last_worked: ?string, next_in_old_group: ?string, first_in_new_group: ?string,
     *     rest_hours: ?float, findings: list<array<string, mixed>>, conflicts: int, new_pattern: ?string,
     *     leaves: list<string>
     * }
     */
    public function preview(Employee $employee, WorkGroup $target, CarbonImmutable $effectiveOn, bool $keepPersonalPattern = false): array
    {
        $from = $employee->groupOn($effectiveOn->subDay());

        $lastWorked = $this->workingEntries($employee)
            ->whereDate('work_date', '<', $effectiveOn->toDateString())
            ->orderByDesc('starts_at')
            ->first();
        $nextOld = $from === null ? null : $this->workingEntries($employee)
            ->whereHas('version.roster', fn ($rosters) => $rosters->where('work_group_id', $from->getKey()))
            ->whereDate('work_date', '>=', $effectiveOn->toDateString())
            ->orderBy('starts_at')
            ->first();
        $firstNew = $this->generator->firstShiftIn($target, $employee, $effectiveOn, $keepPersonalPattern);

        $lastShift = $lastWorked === null ? null : [
            'start' => $lastWorked->starts_at,
            'end' => $lastWorked->ends_at,
            'code' => $lastWorked->shiftType->code,
            'label' => $lastWorked->shiftType->name,
            'date' => $lastWorked->work_date->toDateString(),
        ];

        $conflicts = RosterEntry::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', '>=', $effectiveOn->toDateString())
            ->whereIn('roster_version_id', RosterVersion::publishedIds())
            ->working()
            ->whereHas('version.roster', fn ($rosters) => $rosters->where('work_group_id', $target->getKey()))
            ->count();

        $pattern = GroupPattern::query()
            ->where('work_group_id', $target->getKey())
            ->whereDate('starts_on', '<=', $effectiveOn->toDateString())
            ->with('version.pattern')
            ->orderByDesc('starts_on')
            ->first();

        return [
            'from' => $from?->name,
            'to' => $target->name,
            'effective_on' => $effectiveOn->toDateString(),
            'last_worked' => $lastWorked?->starts_at?->format('Y-m-d H:i'),
            'next_in_old_group' => $nextOld?->starts_at?->format('Y-m-d H:i'),
            'first_in_new_group' => $firstNew === null ? null : $firstNew['start']->format('Y-m-d H:i'),
            'rest_hours' => $lastShift !== null && $firstNew !== null
                ? round($lastShift['end']->diffInMinutes($firstNew['start'], false) / 60, 1)
                : null,
            'findings' => $this->rules->check(array_values(array_filter([$lastShift, $firstNew]))),
            'conflicts' => $conflicts,
            'new_pattern' => $pattern?->version?->pattern?->name,
            'leaves' => LeaveRequest::query()
                ->where('employee_id', $employee->getKey())
                ->where('status', LeaveRequest::STATUS_APPROVED)
                ->whereDate('ends_on', '>=', $effectiveOn->toDateString())
                ->with('leaveType')
                ->orderBy('starts_on')
                ->get()
                ->map(fn (LeaveRequest $leave): string => $leave->leaveType->label().' من '.$leave->starts_on->format('j/n/Y').' إلى '.$leave->ends_on->format('j/n/Y'))
                ->all(),
        ];
    }

    /**
     * Moves the employee. Refused when a rest rule would be broken. Warnings are stored with the transfer.
     */
    public function confirm(
        Employee $employee,
        WorkGroup $target,
        CarbonImmutable $effectiveOn,
        string $reason,
        bool $keepPersonalPattern,
        User $by,
    ): GroupTransfer {
        if ($effectiveOn->lt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['effective_on' => 'لا يمكن النقل بتاريخ سابق.']);
        }

        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب النقل.']);
        }

        $preview = $this->preview($employee, $target, $effectiveOn, $keepPersonalPattern);

        $blocks = collect($preview['findings'])->where('severity', RestRuleEngine::SEVERITY_BLOCK)->pluck('message')->all();

        if ($blocks !== []) {
            throw ValidationException::withMessages(['rest' => $blocks]);
        }

        return DB::transaction(function () use ($employee, $target, $effectiveOn, $reason, $keepPersonalPattern, $by, $preview): GroupTransfer {
            Employee::query()->whereKey($employee->getKey())->lockForUpdate()->first();

            $from = $employee->groupOn($effectiveOn->subDay());

            if ($from !== null) {
                $this->closeGroupAssignment($employee, $effectiveOn);
                $this->removeFutureEntries($employee, $from, $effectiveOn, $by);
            }

            $this->membership->assign($employee, $target, $effectiveOn, $reason, $by);

            if (! $keepPersonalPattern) {
                $this->closeOverride($employee, $effectiveOn);
            }

            $this->addFutureEntries($employee, $target, $effectiveOn, $by);

            $transfer = GroupTransfer::query()->create([
                'employee_id' => $employee->getKey(),
                'from_group_id' => $from?->getKey(),
                'to_group_id' => $target->getKey(),
                'effective_on' => $effectiveOn->toDateString(),
                'reason' => $reason,
                'kept_personal_pattern' => $keepPersonalPattern,
                'approved_by' => $by->getKey(),
                'warnings' => $preview['findings'],
            ]);

            $this->audit->record(
                action: 'group.transfer',
                subject: $employee,
                after: [
                    'from' => $from?->name,
                    'to' => $target->name,
                    'effective_on' => $effectiveOn->toDateString(),
                    'kept_personal_pattern' => $keepPersonalPattern,
                ],
                reason: $reason,
            );

            return $transfer;
        });
    }

    /** @return Builder<RosterEntry> The employee's shifts on the rosters in use, in any group. */
    private function workingEntries(Employee $employee): Builder
    {
        return RosterEntry::query()
            ->whereIn('roster_version_id', RosterVersion::currentIds())
            ->where('employee_id', $employee->getKey())
            ->working()
            ->with('shiftType');
    }

    private function closeGroupAssignment(Employee $employee, CarbonInterface $effectiveOn): void
    {
        $open = $employee->groupAssignments()
            ->whereDate('starts_on', '<=', $effectiveOn->subDay()->toDateString())
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $effectiveOn->toDateString()))
            ->first();

        if ($open !== null) {
            $open->update(['ends_on' => $effectiveOn->copy()->subDay()->toDateString()]);
        }
    }

    private function closeOverride(Employee $employee, CarbonInterface $effectiveOn): void
    {
        EmployeePatternOverride::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('starts_on', '<', $effectiveOn->toDateString())
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $effectiveOn->toDateString()))
            ->update(['ends_on' => $effectiveOn->copy()->subDay()->toDateString()]);
    }

    /** Future entries in the old group go away. A cover already agreed there stays. */
    private function removeFutureEntries(Employee $employee, WorkGroup $from, CarbonInterface $effectiveOn, User $by): void
    {
        $entries = fn (RosterVersion $version): Builder => RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->where('employee_id', $employee->getKey())
            ->where('status', '!=', RosterEntry::STATUS_COVER)
            ->whereDate('work_date', '>=', $effectiveOn->toDateString());

        foreach ($this->rostersFrom($from, $effectiveOn) as $roster) {
            $this->versioner->amend(
                $roster,
                $by,
                "نقل {$employee->full_name} من {$from->name}",
                affects: fn (RosterVersion $version): bool => $entries($version)->exists(),
                change: fn (RosterVersion $version): int => $entries($version)->delete(),
            );
        }
    }

    /** Puts the employee on the new group's rosters, with the days its pattern gives them. */
    private function addFutureEntries(Employee $employee, WorkGroup $target, CarbonInterface $effectiveOn, User $by): void
    {
        if (! GroupPattern::query()->where('work_group_id', $target->getKey())->exists()) {
            return;
        }

        foreach ($this->rostersFrom($target, $effectiveOn) as $roster) {
            $this->versioner->amend(
                $roster,
                $by,
                "نقل {$employee->full_name} إلى {$target->name}",
                affects: fn (RosterVersion $version): bool => $this->generator->lacks($version, $employee),
                change: fn (RosterVersion $version): int => $this->generator->addMissing($version, $employee),
            );
        }
    }

    /** @return Collection<int, Roster> */
    private function rostersFrom(WorkGroup $group, CarbonInterface $day): Collection
    {
        return Roster::query()
            ->where('work_group_id', $group->getKey())
            ->whereDate('period_end', '>=', $day->toDateString())
            ->get();
    }
}
