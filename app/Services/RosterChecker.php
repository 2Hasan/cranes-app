<?php

namespace App\Services;

use App\Models\GroupMinStaff;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use Illuminate\Support\Collection;

/**
 * Checks a roster version for rest-rule findings per employee and for shifts below their minimum staff.
 */
class RosterChecker
{
    public function __construct(private RestRuleEngine $rules) {}

    /**
     * @return array{findings: list<array<string, mixed>>, understaffed: list<array<string, mixed>>}
     */
    public function check(RosterVersion $version): array
    {
        $version->loadMissing('roster.group');

        $entries = RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->working()
            ->with(['employee', 'shiftType'])
            ->orderBy('starts_at')
            ->get();

        return [
            'findings' => $this->restFindings($entries),
            'understaffed' => $this->understaffed($version, $entries),
        ];
    }

    /**
     * @param  Collection<int, RosterEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function restFindings(Collection $entries): array
    {
        $findings = [];

        foreach ($entries->groupBy('employee_id') as $employeeEntries) {
            $shifts = $employeeEntries->map(fn (RosterEntry $entry): array => [
                'start' => $entry->starts_at,
                'end' => $entry->ends_at,
                'code' => $entry->shiftType->code,
                'label' => $entry->shiftType->name,
                'date' => $entry->work_date->toDateString(),
            ])->all();

            foreach ($this->rules->check($shifts) as $finding) {
                $findings[] = [
                    ...$finding,
                    'employee' => $employeeEntries->first()->employee->full_name,
                ];
            }
        }

        return $findings;
    }

    /**
     * @param  Collection<int, RosterEntry>  $entries
     * @return list<array<string, mixed>>
     */
    private function understaffed(RosterVersion $version, Collection $entries): array
    {
        $minimums = GroupMinStaff::query()
            ->where('work_group_id', $version->roster->work_group_id)
            ->with('shiftType')
            ->get();

        $counts = $entries->groupBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString().'|'.$entry->shift_type_id);
        $shortages = [];

        foreach ($minimums as $minimum) {
            $day = $version->roster->period_start->copy();

            while ($day->lte($version->roster->period_end)) {
                $key = $day->toDateString().'|'.$minimum->shift_type_id;
                $count = $counts->get($key)?->count() ?? 0;

                if ($count < $minimum->minimum) {
                    $shortages[] = [
                        'date' => $day->toDateString(),
                        'shift' => $minimum->shiftType->name,
                        'count' => $count,
                        'minimum' => $minimum->minimum,
                    ];
                }

                $day = $day->addDay();
            }
        }

        return $shortages;
    }
}
