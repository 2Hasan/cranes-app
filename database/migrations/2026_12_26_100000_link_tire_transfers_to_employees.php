<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The names of everyone who took the cones, which can be longer than one typed name.
        Schema::table('tire_transfers', function (Blueprint $table) {
            $table->text('handled_by')->change();
        });

        Schema::create('employee_tire_transfer', function (Blueprint $table) {
            $table->foreignId('tire_transfer_id')->constrained('tire_transfers')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();

            $table->primary(['tire_transfer_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_tire_transfer');

        DB::table('tire_transfers')->update(['handled_by' => DB::raw('substr(handled_by, 1, 120)')]);

        Schema::table('tire_transfers', function (Blueprint $table) {
            $table->string('handled_by', 120)->change();
        });
    }
};
