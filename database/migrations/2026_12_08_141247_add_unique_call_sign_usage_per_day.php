<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A worked shift is counted once per employee, group and day. The database enforces it too, so two
 * overlapping scheduler runs cannot count the same shift twice.
 */
return new class extends Migration
{
    private const INDEX = 'call_sign_usages_daily_unique';

    public function up(): void
    {
        Schema::table('call_sign_usages', function (Blueprint $table): void {
            $table->unique(['employee_id', 'work_group_id', 'work_date'], self::INDEX);
        });
    }

    public function down(): void
    {
        Schema::table('call_sign_usages', function (Blueprint $table): void {
            $table->dropUnique(self::INDEX);
        });
    }
};
