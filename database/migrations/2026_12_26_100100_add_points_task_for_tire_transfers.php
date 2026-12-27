<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Taking cones to another site earns points too. The task starts with what a return is worth, and the admin can give it
 * a value of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        $return = DB::table('points_tasks')->where('source', 'tire_return')->orderByDesc('is_active')->orderBy('id')->first();

        DB::table('points_tasks')->insert([
            'name' => 'نقل مطاط',
            'description' => 'يُحتسب تلقائياً من عمليات نقل المطاط.',
            'points' => $return->points ?? 0,
            'source' => 'tire_transfer',
            'approves_automatically' => $return->approves_automatically ?? false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A task that already earned points stays, because its entries do.
     */
    public function down(): void
    {
        DB::table('points_tasks')
            ->where('source', 'tire_transfer')
            ->whereNotIn('id', DB::table('points_ledger_entries')->whereNotNull('points_task_id')->select('points_task_id'))
            ->delete();
    }
};
