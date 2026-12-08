<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The call names and the points values are the admin's to set. The placeholder rows from the first migrations
 * are removed where nothing uses them yet, and the placeholder points go to zero.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const SEEDED_CALL_SIGNS = ['س1', 'ش2', 'س4', 'ش3'];

    /** @var list<string> */
    private const SEEDED_POINTS_TASKS = ['استرجاع مطاط', 'غسل الرافعة'];

    public function up(): void
    {
        DB::table('points_tasks')
            ->whereIn('name', self::SEEDED_POINTS_TASKS)
            ->where('points', 1)
            ->update(['points' => 0]);

        $seededIds = DB::table('call_signs')->whereIn('code', self::SEEDED_CALL_SIGNS)->pluck('id');

        foreach ($seededIds as $callSignId) {
            $inUse = DB::table('call_sign_sequence_items')->where('call_sign_id', $callSignId)->exists()
                || DB::table('employee_call_sign_pins')->where('call_sign_id', $callSignId)->exists()
                || DB::table('call_sign_usages')->where('call_sign_id', $callSignId)->exists()
                || DB::table('roster_entries')->where('call_sign_id', $callSignId)->exists();

            if (! $inUse) {
                DB::table('call_signs')->where('id', $callSignId)->delete();
            }
        }
    }

    /**
     * Removed rows are not restored: the admin adds the call names.
     */
    public function down(): void
    {
        //
    }
};
