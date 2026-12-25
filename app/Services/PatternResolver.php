<?php

namespace App\Services;

use App\Models\EmployeePatternOverride;
use App\Models\GroupPattern;
use App\Models\PatternStep;
use App\Models\PatternVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Works out which step of a pattern falls on a given day. Lists are passed in so a whole period
 * is resolved without querying the database for each day.
 */
class PatternResolver
{
    /**
     * The pattern version and its anchor date that apply to an employee on a day.
     * A personal override wins over the group's pattern, and both are effective-dated.
     *
     * @param  Collection<int, GroupPattern>  $groupPatterns  Patterns of one group.
     * @param  Collection<int, EmployeePatternOverride>  $overrides  Overrides of one employee.
     * @return array{version: PatternVersion, anchor: CarbonImmutable}|null
     */
    public function cycleOn(CarbonImmutable $day, Collection $groupPatterns, Collection $overrides): ?array
    {
        $override = $overrides
            ->filter(fn (EmployeePatternOverride $item): bool => $item->starts_on->lte($day)
                && ($item->ends_on === null || $item->ends_on->gte($day)))
            ->sortByDesc(fn (EmployeePatternOverride $item): int => $item->starts_on->getTimestamp())
            ->first();

        if ($override !== null) {
            return ['version' => $override->version, 'anchor' => CarbonImmutable::instance($override->anchor_date)];
        }

        $groupPattern = $groupPatterns
            ->filter(fn (GroupPattern $item): bool => $item->starts_on->lte($day))
            ->sortByDesc(fn (GroupPattern $item): int => $item->starts_on->getTimestamp())
            ->first();

        if ($groupPattern === null) {
            return null;
        }

        return ['version' => $groupPattern->version, 'anchor' => CarbonImmutable::instance($groupPattern->anchor_date)];
    }

    /**
     * The step on a day. The anchor date is step 1 of the cycle; days before it wrap around.
     *
     * @param  array{version: PatternVersion, anchor: CarbonImmutable}  $cycle
     */
    public function stepOn(CarbonImmutable $day, array $cycle): ?PatternStep
    {
        $steps = $cycle['version']->steps->values();
        $count = $steps->count();

        if ($count === 0) {
            return null;
        }

        $offset = (int) $cycle['anchor']->startOfDay()->diffInDays($day->startOfDay(), false);

        return $steps[(($offset % $count) + $count) % $count];
    }

    /**
     * All the patterns of a group with their steps, for the methods of this class.
     *
     * @return EloquentCollection<int, GroupPattern>
     */
    public function patternsOf(int $groupId): EloquentCollection
    {
        return GroupPattern::query()
            ->where('work_group_id', $groupId)
            ->with('version.steps.shiftType')
            ->orderBy('starts_on')
            ->get();
    }

    /**
     * The step on a day. A group's first pattern also fills the days before it: the group had no other one then.
     *
     * @param  EloquentCollection<int, GroupPattern>  $groupPatterns
     * @param  Collection<int, EmployeePatternOverride>  $overrides
     */
    public function plannedStepOn(CarbonImmutable $day, EloquentCollection $groupPatterns, Collection $overrides): ?PatternStep
    {
        if ($groupPatterns->isEmpty()) {
            return null;
        }

        $cycle = $this->cycleOn($day, $groupPatterns, $overrides)
            ?? $this->cycleOn(CarbonImmutable::instance($groupPatterns->first()->starts_on), $groupPatterns, collect());

        return $cycle === null ? null : $this->stepOn($day, $cycle);
    }
}
