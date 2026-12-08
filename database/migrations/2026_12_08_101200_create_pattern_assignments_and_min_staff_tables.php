<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_patterns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_group_id')->constrained('work_groups')->restrictOnDelete();
            $table->foreignId('pattern_version_id')->constrained('pattern_versions')->restrictOnDelete();
            $table->date('anchor_date');
            $table->date('starts_on');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['work_group_id', 'starts_on']);
        });

        Schema::create('employee_pattern_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('pattern_version_id')->constrained('pattern_versions')->restrictOnDelete();
            $table->date('anchor_date');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'starts_on']);
        });

        Schema::create('group_min_staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_group_id')->constrained('work_groups')->cascadeOnDelete();
            $table->foreignId('shift_type_id')->constrained('shift_types')->restrictOnDelete();
            $table->unsignedInteger('minimum');
            $table->timestamps();

            $table->unique(['work_group_id', 'shift_type_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_min_staff');
        Schema::dropIfExists('employee_pattern_overrides');
        Schema::dropIfExists('group_patterns');
    }
};
