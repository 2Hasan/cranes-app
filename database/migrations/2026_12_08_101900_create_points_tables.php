<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('points_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->unsignedInteger('points')->default(0);
            $table->string('source', 30)->default('manual');
            $table->boolean('approves_automatically')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('points_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('points_task_id')->nullable()->constrained('points_tasks')->restrictOnDelete();
            $table->string('kind', 20);
            $table->integer('points');
            $table->string('source_type', 60)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('reference', 120)->nullable();
            $table->string('idempotency_key', 160)->unique();
            $table->date('operation_date');
            $table->string('status', 20)->default('pending');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['employee_id', 'status']);
            $table->index(['status', 'operation_date']);
        });

        Schema::create('points_unmatched', function (Blueprint $table) {
            $table->id();
            $table->string('source_type', 60);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('operation_date');
            $table->string('reference', 120)->nullable();
            $table->string('status', 20)->default('open');
            $table->foreignId('resolved_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['source_type', 'source_id']);
        });

        Schema::create('reward_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->unsignedInteger('points_required');
            $table->string('reward_type', 20)->default('leave_days');
            $table->unsignedInteger('reward_days')->nullable();
            $table->decimal('reward_value', 10, 2)->nullable();
            $table->foreignId('leave_type_id')->nullable()->constrained('leave_types')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->timestamps();
        });

        Schema::create('point_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('reward_rule_id')->constrained('reward_rules')->restrictOnDelete();
            $table->string('status', 20)->default('eligible');
            $table->unsignedInteger('points_snapshot');
            $table->timestamp('requested_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'status']);
        });

        $now = now();

        DB::table('points_tasks')->insert([
            ['name' => 'استرجاع مطاط', 'description' => 'يُحتسب تلقائياً من عمليات استرجاع المطاط.', 'points' => 1, 'source' => 'tire_return', 'approves_automatically' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'غسل الرافعة', 'description' => 'يسجله المشرف يدوياً.', 'points' => 1, 'source' => 'manual', 'approves_automatically' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('point_claims');
        Schema::dropIfExists('reward_rules');
        Schema::dropIfExists('points_unmatched');
        Schema::dropIfExists('points_ledger_entries');
        Schema::dropIfExists('points_tasks');
    }
};
