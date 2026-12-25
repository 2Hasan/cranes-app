<?php

namespace App\Services;

use App\Models\RosterEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Suggests who can cover a shift on a day, from all the groups: those on the day or first-night shift, or on their day
 * off, who did not work the last night just before it. Someone resting after the last night is not one of them.
 */
class RosterSuggester
{
    /**
     * @param  list<int>  $versionIds  The versions on show that day.
     * @return Collection<int, RosterEntry>
     */
    public function candidates(array $versionIds, CarbonImmutable $day, int $excludeEmployeeId): Collection
    {
        $tired = RosterEntry::query()
            ->whereIn('roster_version_id', $versionIds)
            ->whereDate('work_date', $day->subDay()->toDateString())
            ->working()
            ->whereHas('shiftType', fn ($shifts) => $shifts->where('code', 'last_night'))
            ->pluck('employee_id');

        return RosterEntry::query()
            ->whereIn('roster_version_id', $versionIds)
            ->whereDate('work_date', $day->toDateString())
            ->where('employee_id', '!=', $excludeEmployeeId)
            ->whereNotIn('employee_id', $tired)
            ->with(['employee', 'shiftType'])
            ->get()
            ->filter(fn (RosterEntry $entry): bool => $entry->status === RosterEntry::STATUS_LEAVE
                || ($entry->status === RosterEntry::STATUS_OFF && $entry->off_label === RosterEntry::CYCLE_DAY_OFF)
                || ($entry->isWorking() && in_array($entry->shiftType->code, ['day', 'first_night'], true)))
            ->sortBy(fn (RosterEntry $entry): string => $entry->employee->full_name)
            ->values();
    }
}
