<?php

namespace App\Services;

use App\Models\GroupMinStaff;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Checks a roster version for rest-rule findings per employee and for shifts below their minimum staff.
 */
class RosterChecker
{
    public function __construct(
        private RestRuleEngine $rules,
        private PatternResolver $patterns,
    ) {}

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
     * The same in words: what stops an approval, and what it needs a reason for. Each line names who and when.
     *
     * @param  array{findings: list<array<string, mixed>>, understaffed: list<array<string, mixed>>}|null  $checked  What check() gave, when it was already called.
     * @return array{blocks: list<string>, warnings: list<string>}
     */
    public function describe(RosterVersion $version, ?array $checked = null): array
    {
        $checked ??= $this->check($version);
        $findings = collect($checked['findings'])->map(fn (array $finding): array => [
            'blocks' => $finding['severity'] === RestRuleEngine::SEVERITY_BLOCK,
            'line' => $finding['employee'].' يوم '.CarbonImmutable::parse($finding['date'])->format('j/n').': '.$finding['message'],
        ]);

        return [
            'blocks' => $findings->where('blocks', true)->pluck('line')->values()->all(),
            'warnings' => [
                ...$findings->where('blocks', false)->pluck('line'),
                ...array_map(fn (array $shortage): string => sprintf(
                    '%s يوم %s، نوبة %s: %d من %d',
                    $version->roster->group->name,
                    CarbonImmutable::parse($shortage['date'])->format('j/n'),
                    $shortage['shift'],
                    $shortage['count'],
                    $shortage['minimum'],
                ), $checked['understaffed']),
            ],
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
     * A minimum is for the days the group's own pattern puts it on that shift. On the others it is on another shift or off.
     *
     * @param  Collection<int, RosterEntry>  $entries
     * @return list<array<string, mixed>>
     */
    private function understaffed(RosterVersion $version, Collection $entries): array
    {
        $minimums = GroupMinStaff::query()
            ->where('work_group_id', $version->roster->work_group_id)
            ->with('shiftType')
            ->get()
            ->keyBy('shift_type_id');

        if ($minimums->isEmpty()) {
            return [];
        }

        $patterns = $this->patterns->patternsOf($version->roster->work_group_id);
        $counts = $entries->groupBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString().'|'.$entry->shift_type_id);
        $shortages = [];

        for ($day = CarbonImmutable::instance($version->roster->period_start); $day->lte($version->roster->period_end); $day = $day->addDay()) {
            $minimum = $minimums->get($this->patterns->plannedStepOn($day, $patterns, collect())?->shift_type_id);
            $count = $counts->get($day->toDateString().'|'.$minimum?->shift_type_id)?->count() ?? 0;

            if ($minimum !== null && $count < $minimum->minimum) {
                $shortages[] = [
                    'date' => $day->toDateString(),
                    'shift' => $minimum->shiftType->name,
                    'count' => $count,
                    'minimum' => $minimum->minimum,
                ];
            }
        }

        return $shortages;
    }
}
