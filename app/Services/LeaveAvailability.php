<?php

namespace App\Services;

use App\Models\EmployeeGroupAssignment;
use App\Models\GroupMinStaff;
use App\Models\LeaveRequest;
use App\Models\Roster;
use App\Models\RosterEntry;
use Carbon\CarbonImmutable;

/**
 * Warnings shown before a leave is approved: too many people on leave in the group at once,
 * or a shift that would fall below its minimum staff.
 */
class LeaveAvailability
{
    public function __construct(private WorkforceSettings $settings) {}

    /**
     * @return list<array{type: string, date: string, message: string}>
     */
    public function warnings(LeaveRequest $request): array
    {
        $employee = $request->employee;
        $group = $employee->groupOn(CarbonImmutable::instance($request->starts_on));

        if ($group === null) {
            return [];
        }

        $limit = $group->max_concurrent_leaves ?? (int) $this->settings->get('default_concurrent_leave_limit');
        $minimums = GroupMinStaff::query()->where('work_group_id', $group->getKey())->with('shiftType')->get();
        $warnings = [];

        for ($day = CarbonImmutable::instance($request->starts_on); $day->lte($request->ends_on); $day = $day->addDay()) {
            $date = $day->toDateString();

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
                ->count();

            if ($onLeave + 1 > $limit) {
                $warnings[] = [
                    'type' => 'concurrency',
                    'date' => $date,
                    'message' => "{$date}: عدد المجازين في {$group->name} سيصبح ".($onLeave + 1)." والحد {$limit}.",
                ];
            }

            foreach ($minimums as $minimum) {
                $scheduled = $this->scheduledCount($group->getKey(), $date, $minimum->shift_type_id, $employee->getKey());

                if ($scheduled < $minimum->minimum) {
                    $warnings[] = [
                        'type' => 'understaffed',
                        'date' => $date,
                        'message' => "{$date}: نوبة {$minimum->shiftType->name} ستنزل إلى {$scheduled} من {$minimum->minimum}.",
                    ];
                }
            }
        }

        return $warnings;
    }

    /** Scheduled working entries for one shift on one day, in the latest roster versions of the group, without this employee. */
    private function scheduledCount(int $groupId, string $date, int $shiftTypeId, int $excludeEmployeeId): int
    {
        $versionIds = Roster::query()
            ->where('work_group_id', $groupId)
            ->whereDate('period_start', '<=', $date)
            ->whereDate('period_end', '>=', $date)
            ->get()
            ->map(fn (Roster $roster) => $roster->latestVersion()?->getKey())
            ->filter()
            ->values();

        return RosterEntry::query()
            ->whereIn('roster_version_id', $versionIds)
            ->whereDate('work_date', $date)
            ->where('shift_type_id', $shiftTypeId)
            ->where('status', RosterEntry::STATUS_SCHEDULED)
            ->where('employee_id', '!=', $excludeEmployeeId)
            ->count();
    }
}
