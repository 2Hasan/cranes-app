<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The names of everyone who brought the cones back, which can be longer than one typed name.
        Schema::table('tire_returns', function (Blueprint $table) {
            $table->text('returned_by')->change();
        });

        Schema::create('employee_tire_return', function (Blueprint $table) {
            $table->foreignId('tire_return_id')->constrained('tire_returns')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();

            $table->primary(['tire_return_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_tire_return');

        DB::table('tire_returns')->update(['returned_by' => DB::raw('substr(returned_by, 1, 120)')]);

        Schema::table('tire_returns', function (Blueprint $table) {
            $table->string('returned_by', 120)->change();
        });
    }
};
