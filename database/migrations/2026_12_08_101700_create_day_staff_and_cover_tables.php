<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('day_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->unique()->constrained('employees')->restrictOnDelete();
            $table->time('starts_at');
            $table->time('ends_at');
            $table->json('working_weekdays');
            $table->timestamps();
        });

        Schema::create('day_attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('attendance_date');
            $table->boolean('present');
            $table->string('note', 500)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'attendance_date']);
        });

        Schema::create('cover_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('work_group_id')->constrained('work_groups')->restrictOnDelete();
            $table->foreignId('shift_type_id')->constrained('shift_types')->restrictOnDelete();
            $table->date('work_date');
            $table->decimal('hours', 5, 2);
            $table->string('reason', 500);
            $table->string('status', 20)->default('requested');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'work_date']);
            $table->index(['work_group_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cover_assignments');
        Schema::dropIfExists('day_attendance');
        Schema::dropIfExists('day_schedules');
    }
};
