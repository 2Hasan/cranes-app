<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rosters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_group_id')->constrained('work_groups')->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['work_group_id', 'period_start']);
        });

        Schema::create('roster_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('roster_id')->constrained('rosters')->restrictOnDelete();
            $table->unsignedInteger('version_no');
            $table->string('status', 20)->default('draft');
            $table->string('reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['roster_id', 'version_no']);
        });

        Schema::create('roster_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('roster_version_id')->constrained('roster_versions')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('work_date');
            $table->foreignId('shift_type_id')->nullable()->constrained('shift_types')->restrictOnDelete();
            $table->string('off_label', 40)->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->string('source', 20)->default('pattern');
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->timestamps();

            $table->unique(['roster_version_id', 'employee_id', 'work_date']);
            $table->index(['employee_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('roster_entries');
        Schema::dropIfExists('roster_versions');
        Schema::dropIfExists('rosters');
    }
};
