<?php

use App\Models\RosterEntry;
use App\Services\PatternResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A day off that was cut is marked on the schedules whether it adds a compensatory day or not, so the two are kept
 * apart. Those moved from their day off before it was remembered are marked too, from their cycle, and get no day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roster_entries', function (Blueprint $table) {
            $table->boolean('earns_day_off')->default(true)->after('own_day_off');
        });

        $this->markEarlierOnes(app(PatternResolver::class));
    }

    public function down(): void
    {
        DB::table('roster_entries')->where('earns_day_off', false)->update(['own_day_off' => null]);

        Schema::table('roster_entries', function (Blueprint $table) {
            $table->dropColumn('earns_day_off');
        });
    }

    private function markEarlierOnes(PatternResolver $patterns): void
    {
        $ofGroup = [];

        RosterEntry::query()
            ->whereNull('own_day_off')
            ->whereNotNull('shift_type_id')
            ->whereIn('source', [RosterEntry::SOURCE_MANUAL, RosterEntry::SOURCE_COVER])
            ->with('employee.patternOverrides.version.steps')
            ->chunkById(500, function (Collection $entries) use ($patterns, &$ofGroup): void {
                foreach ($entries as $entry) {
                    $day = CarbonImmutable::instance($entry->work_date);
                    $groupId = $entry->employee?->groupOn($day)?->getKey();

                    if ($groupId === null) {
                        continue;
                    }

                    $ofGroup[$groupId] ??= $patterns->patternsOf($groupId);
                    $step = $patterns->plannedStepOn($day, $ofGroup[$groupId], $entry->employee->patternOverrides);

                    if ($step?->isOff()) {
                        DB::table('roster_entries')->where('id', $entry->getKey())->update([
                            'own_day_off' => $step->off_label ?? RosterEntry::REST,
                            'earns_day_off' => false,
                        ]);
                    }
                }
            });
    }
};
