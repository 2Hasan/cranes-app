<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeePatternOverride;
use App\Models\GroupPattern;
use App\Models\GroupTransfer;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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
        private AuditLogger $audit,
    ) {}

    /**
     * @return array{
     *     from: ?string, to: string, effective_on: string,
     *     last_worked: ?string, next_in_old_group: ?string, first_in_new_group: ?string,
     *     rest_hours: ?float, findings: list<array<string, mixed>>, conflicts: int, new_pattern: ?string
     * }
     */
    public function preview(Employee $employee, WorkGroup $target, CarbonImmutable $effectiveOn): array
    {
        $from = $employee->groupOn($effectiveOn->subDay());

        $lastWorked = $this->workingEntries($employee, $from?->getKey(), before: $effectiveOn)->last();
        $nextOld = $this->workingEntries($employee, $from?->getKey(), from: $effectiveOn)->first();
        $firstNew = $this->workingEntries($employee, $target->getKey(), from: $effectiveOn)->first();

        $shifts = collect([$lastWorked, $firstNew])
            ->filter()
            ->map(fn (RosterEntry $entry): array => [
                'start' => $entry->starts_at,
                'end' => $entry->ends_at,
                'code' => $entry->shiftType->code,
                'label' => $entry->shiftType->name,
                'date' => $entry->work_date->toDateString(),
            ])
            ->values()
            ->all();

        $conflicts = RosterEntry::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', '>=', $effectiveOn->toDateString())
            ->working()
            ->whereHas('version', fn ($versions) => $versions
                ->where('status', 'approved')
                ->whereHas('roster', fn ($rosters) => $rosters->where('work_group_id', $target->getKey())))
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
            'first_in_new_group' => $firstNew?->starts_at?->format('Y-m-d H:i'),
            'rest_hours' => $lastWorked !== null && $firstNew !== null
                ? round($lastWorked->ends_at->diffInMinutes($firstNew->starts_at, false) / 60, 1)
                : null,
            'findings' => $this->rules->check($shifts),
            'conflicts' => $conflicts,
            'new_pattern' => $pattern?->version?->pattern?->name,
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

        $preview = $this->preview($employee, $target, $effectiveOn);

        $blocks = collect($preview['findings'])->where('severity', RestRuleEngine::SEVERITY_BLOCK)->pluck('message')->all();

        if ($blocks !== []) {
            throw ValidationException::withMessages(['rest' => $blocks]);
        }

        return DB::transaction(function () use ($employee, $target, $effectiveOn, $reason, $keepPersonalPattern, $by, $preview): GroupTransfer {
            Employee::query()->whereKey($employee->getKey())->lockForUpdate()->first();

            $from = $employee->groupOn($effectiveOn->subDay());

            if ($from !== null) {
                $this->closeGroupAssignment($employee, $effectiveOn);
                $this->removeFutureEntries($employee, $from, $effectiveOn, $by, $reason);
            }

            $this->membership->assign($employee, $target, $effectiveOn, $reason, $by);

            if (! $keepPersonalPattern) {
                $this->closeOverride($employee, $effectiveOn);
            }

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

    /**
     * @return Collection<int, RosterEntry>
     */
    private function workingEntries(Employee $employee, ?int $groupId, ?CarbonInterface $from = null, ?CarbonInterface $before = null): Collection
    {
        if ($groupId === null) {
            return new Collection;
        }

        return RosterEntry::query()
            ->where('employee_id', $employee->getKey())
            ->working()
            ->whereHas('version.roster', fn ($rosters) => $rosters->where('work_group_id', $groupId))
            ->when($from !== null, fn ($query) => $query->whereDate('work_date', '>=', $from->toDateString()))
            ->when($before !== null, fn ($query) => $query->whereDate('work_date', '<', $before->toDateString()))
            ->with('shiftType')
            ->orderBy('starts_at')
            ->get();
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

    /**
     * Future entries in the old group go away. An approved roster gets a new draft first.
     */
    private function removeFutureEntries(Employee $employee, WorkGroup $from, CarbonInterface $effectiveOn, User $by, string $reason): void
    {
        $rosters = Roster::query()
            ->where('work_group_id', $from->getKey())
            ->whereDate('period_end', '>=', $effectiveOn->toDateString())
            ->get();

        foreach ($rosters as $roster) {
            $latest = $roster->latestVersion();

            if ($latest === null) {
                continue;
            }

            $version = $latest->isApproved()
                ? $this->versioner->newDraft($roster, $by, $reason)
                : $latest;

            RosterEntry::query()
                ->where('roster_version_id', $version->getKey())
                ->where('employee_id', $employee->getKey())
                ->whereDate('work_date', '>=', $effectiveOn->toDateString())
                ->delete();
        }
    }
}
