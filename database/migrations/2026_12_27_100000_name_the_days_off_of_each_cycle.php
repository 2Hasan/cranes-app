<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The first day off after the shifts is «راحة» and those that follow it are «إجازة شفت», in the saved cycles and on the
 * rosters already made. A day off under any other name keeps it, and so does one that someone was moved to by hand.
 */
return new class extends Migration
{
    private const REST = 'راحة';

    private const SHIFT_LEAVE = 'إجازة شفت';

    private const OLD_NAME = 'إجازة';

    public function up(): void
    {
        $versions = DB::table('pattern_steps')->orderBy('position')->get()->groupBy('pattern_version_id');

        foreach ($versions as $steps) {
            $this->nameSteps($steps->values());
        }

        DB::table('roster_entries')->where('status', 'off')->where('off_label', self::OLD_NAME)->update(['off_label' => self::SHIFT_LEAVE]);

        $this->nameEntries();
    }

    public function down(): void
    {
        DB::table('pattern_steps')->where('off_label', self::SHIFT_LEAVE)->update(['off_label' => self::OLD_NAME]);
        DB::table('roster_entries')->where('status', 'off')->where('off_label', self::SHIFT_LEAVE)->update(['off_label' => self::OLD_NAME]);
    }

    /** @param  Collection<int, stdClass>  $steps  The steps of one cycle in their order. */
    private function nameSteps(Collection $steps): void
    {
        $count = $steps->count();
        $isOff = fn (int $index): bool => $count > 1 && $steps[($index + $count) % $count]->shift_type_id === null;

        foreach ($steps as $index => $step) {
            if ($step->shift_type_id !== null || ! in_array($step->off_label, [null, '', self::REST, self::OLD_NAME], true)) {
                continue;
            }

            $isAlone = ! $isOff($index - 1) && ! $isOff($index + 1);
            $follows = $isAlone ? $step->off_label === self::OLD_NAME : $isOff($index - 1);

            DB::table('pattern_steps')->where('id', $step->id)->update(['off_label' => $follows ? self::SHIFT_LEAVE : self::REST]);
        }
    }

    /** Names the days off that a cycle put on the rosters as the cycle names them now. */
    private function nameEntries(): void
    {
        $steps = DB::table('pattern_steps')->orderBy('position')->get()->groupBy('pattern_version_id')->map->values();
        $groupCycles = DB::table('group_patterns')->orderBy('starts_on')->get()->groupBy('work_group_id');
        $ownCycles = DB::table('employee_pattern_overrides')->orderBy('starts_on')->get()->groupBy('employee_id');

        DB::table('roster_entries')
            ->join('roster_versions', 'roster_versions.id', '=', 'roster_entries.roster_version_id')
            ->join('rosters', 'rosters.id', '=', 'roster_versions.roster_id')
            ->where('roster_entries.status', 'off')
            ->where('roster_entries.source', 'pattern')
            ->where(fn ($entries) => $entries->whereNull('roster_entries.off_label')->orWhere('roster_entries.off_label', self::REST))
            ->select('roster_entries.id', 'roster_entries.employee_id', 'roster_entries.work_date', 'rosters.work_group_id')
            ->chunkById(500, function (Collection $entries) use ($steps, $groupCycles, $ownCycles): void {
                $following = $entries->filter(function (stdClass $entry) use ($steps, $groupCycles, $ownCycles): bool {
                    $day = CarbonImmutable::parse($entry->work_date)->startOfDay();
                    $startsBy = fn (stdClass $cycle): bool => CarbonImmutable::parse($cycle->starts_on)->startOfDay()->lte($day);
                    $ofGroup = $groupCycles->get($entry->work_group_id, collect());

                    $cycle = $ownCycles->get($entry->employee_id, collect())
                        ->filter(fn (stdClass $cycle): bool => $startsBy($cycle)
                            && ($cycle->ends_on === null || CarbonImmutable::parse($cycle->ends_on)->startOfDay()->gte($day)))
                        ->last() ?? $ofGroup->filter($startsBy)->last() ?? $ofGroup->first();

                    $cycleSteps = $cycle === null ? collect() : $steps->get($cycle->pattern_version_id, collect());

                    if ($cycleSteps->isEmpty()) {
                        return false;
                    }

                    $count = $cycleSteps->count();
                    $offset = (int) CarbonImmutable::parse($cycle->anchor_date)->startOfDay()->diffInDays($day, false);

                    return $cycleSteps[(($offset % $count) + $count) % $count]->off_label === self::SHIFT_LEAVE;
                });

                DB::table('roster_entries')->whereIn('id', $following->pluck('id'))->update(['off_label' => self::SHIFT_LEAVE]);
            }, 'roster_entries.id', 'id');
    }
};
