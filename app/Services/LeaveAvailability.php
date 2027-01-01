<?php

namespace App\Services;

use App\Models\EmployeeGroupAssignment;
use App\Models\GroupMinStaff;
use App\Models\LeaveRequest;
use App\Models\RosterEntry;
use Carbon\CarbonImmutable;

/**
 * Warnings shown before a leave is approved: too many people on leave in the group at once,
 * or a shift that would fall below its minimum staff.
 */
class LeaveAvailability
{
    public function __construct(
        private WorkforceSettings $settings,
        private RosterSelection $selection,
        private PatternResolver $patterns,
    ) {}

    /**
     * @param  list<int>  $alongside  Those who go on leave with them, not approved yet either.
     * @return list<array{type: string, date: string, message: string}>
     */
    public function warnings(LeaveRequest $request, array $alongside = []): array
    {
        $employee = $request->employee;
        $group = $employee->groupOn(CarbonImmutable::instance($request->starts_on));

        if ($group === null) {
            return [];
        }

        $limit = $group->max_concurrent_leaves ?? (int) $this->settings->get('default_concurrent_leave_limit');
        $minimums = GroupMinStaff::query()->where('work_group_id', $group->getKey())->with('shiftType')->get()->keyBy('shift_type_id');
        $patterns = $this->patterns->patternsOf($group->getKey());
        $warnings = [];

        for ($day = CarbonImmutable::instance($request->starts_on); $day->lte($request->ends_on); $day = $day->addDay()) {
            $date = $day->toDateString();
            $label = $day->format('j/n');

            $memberIds = EmployeeGroupAssignment::query()
                ->where('work_group_id', $group->getKey())
                ->whereDate('starts_on', '<=', $date)
                ->where(fn ($open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $date))
                ->pluck('employee_id');

            $onLeave = LeaveRequest::query()
                ->where('status', LeaveRequest::STATUS_APPROVED)
                ->whereIn('employee_id', $memberIds)
                ->whereDate('starts_on', '<=', $date)
                ->whereDate('ends_on', '>=', $date)
                ->where('id', '!=', $request->getKey())
                ->pluck('employee_id')
                ->merge($memberIds->intersect($alongside))
                ->unique()
                ->diff([$employee->getKey()])
                ->count();

            if ($onLeave + 1 > $limit) {
                $warnings[] = [
                    'type' => 'concurrency',
                    'date' => $date,
                    'message' => "{$label}: عدد المجازين في {$group->name} سيصبح ".($onLeave + 1)." والحد {$limit}.",
                ];
            }

            // Its minimum is for the shift the group works that day.
            $minimum = $minimums->get($this->patterns->plannedStepOn($day, $patterns, collect())?->shift_type_id);
            $scheduled = $minimum === null ? 0 : $this->scheduledCount($group->getKey(), $date, $minimum->shift_type_id, [$employee->getKey(), ...$alongside]);

            if ($minimum !== null && $scheduled < $minimum->minimum) {
                $warnings[] = [
                    'type' => 'understaffed',
                    'date' => $date,
                    'message' => "{$label}: نوبة {$minimum->shiftType->name} ستنخفض إلى {$scheduled} من {$minimum->minimum}.",
                ];
            }
        }

        return $warnings;
    }

    /**
     * Scheduled working entries for one shift on one day, on the group's roster at its newest version, without those going on leave.
     *
     * @param  list<int>  $excludedIds
     */
    private function scheduledCount(int $groupId, string $date, int $shiftTypeId, array $excludedIds): int
    {
        return RosterEntry::query()
            ->where('roster_version_id', $this->selection->rosterFor($groupId, CarbonImmutable::parse($date))?->latestVersion()?->getKey())
            ->whereDate('work_date', $date)
            ->where('shift_type_id', $shiftTypeId)
            ->where('status', RosterEntry::STATUS_SCHEDULED)
            ->whereNotIn('employee_id', $excludedIds)
            ->count();
    }
}
