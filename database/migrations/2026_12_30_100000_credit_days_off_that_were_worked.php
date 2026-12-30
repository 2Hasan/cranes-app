<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A day off that someone was given a shift on is remembered on the roster, and the compensatory leave has a balance for
 * it. Shifts already moved before this are not counted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roster_entries', function (Blueprint $table) {
            $table->string('own_day_off', 40)->nullable()->after('off_label');
        });

        DB::table('leave_types')->where('code', 'compensatory')->update(['has_balance' => true]);
    }

    public function down(): void
    {
        DB::table('leave_types')->where('code', 'compensatory')->update(['has_balance' => false]);

        Schema::table('roster_entries', function (Blueprint $table) {
            $table->dropColumn('own_day_off');
        });
    }
};
