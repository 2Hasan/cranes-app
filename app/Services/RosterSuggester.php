<?php

namespace App\Services;

use App\Models\RosterEntry;
use App\Models\RosterVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Who can cover a shortage on a day: people on the same roster who are on a day shift, a first-night shift or on leave
 * that day, and who did not work the last night before it, because that night would break the rest rule.
 */
class RosterSuggester
{
    /** @return Collection<int, RosterEntry> */
    public function candidates(RosterVersion $version, CarbonImmutable $day, int $excludeEmployeeId): Collection
    {
        return RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->whereDate('work_date', $day->toDateString())
            ->where('employee_id', '!=', $excludeEmployeeId)
            ->with(['employee', 'shiftType'])
            ->get()
            ->filter(fn (RosterEntry $entry): bool => $entry->status === RosterEntry::STATUS_LEAVE
                || ($entry->isWorking() && in_array($entry->shiftType->code, ['day', 'first_night'], true)))
            ->reject(fn (RosterEntry $entry): bool => $this->workedLastNightBefore($version, $entry, $day))
            ->values();
    }

    private function workedLastNightBefore(RosterVersion $version, RosterEntry $entry, CarbonImmutable $day): bool
    {
        return RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->where('employee_id', $entry->employee_id)
            ->whereDate('work_date', $day->subDay()->toDateString())
            ->whereHas('shiftType', fn ($shifts) => $shifts->where('code', 'last_night'))
            ->exists();
    }
}
