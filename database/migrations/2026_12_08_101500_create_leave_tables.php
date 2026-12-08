<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 80);
            $table->string('unit', 10)->default('days');
            $table->boolean('has_balance')->default(false);
            $table->boolean('requires_attachment')->default(false);
            $table->string('approver_role', 20)->default('supervisor');
            $table->string('color', 20)->default('gray');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('leave_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('leave_type_id')->constrained('leave_types')->restrictOnDelete();
            $table->date('entry_date');
            $table->string('kind', 20);
            $table->integer('amount');
            $table->string('reason', 500)->nullable();
            $table->string('source_type', 60)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('idempotency_key', 120)->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['employee_id', 'leave_type_id', 'entry_date']);
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('leave_type_id')->constrained('leave_types')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedInteger('days');
            $table->string('status', 20)->default('requested');
            $table->text('notes')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->string('exception_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'starts_on']);
            $table->index(['status', 'starts_on']);
        });

        Schema::create('leave_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_request_id')->constrained('leave_requests')->cascadeOnDelete();
            $table->string('path', 255);
            $table->string('original_name', 255);
            $table->timestamps();
        });

        $now = now();

        DB::table('leave_types')->insert([
            ['code' => 'annual', 'name' => 'سنوية', 'unit' => 'days', 'has_balance' => true, 'requires_attachment' => false, 'approver_role' => 'supervisor', 'color' => 'teal', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'sick', 'name' => 'مرضية', 'unit' => 'days', 'has_balance' => false, 'requires_attachment' => true, 'approver_role' => 'supervisor', 'color' => 'rose', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'bereavement', 'name' => 'وفاة', 'unit' => 'days', 'has_balance' => false, 'requires_attachment' => false, 'approver_role' => 'admin', 'color' => 'gray', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'casual', 'name' => 'عارضة', 'unit' => 'days', 'has_balance' => false, 'requires_attachment' => false, 'approver_role' => 'supervisor', 'color' => 'indigo', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'compensatory', 'name' => 'تعويضية', 'unit' => 'days', 'has_balance' => false, 'requires_attachment' => false, 'approver_role' => 'supervisor', 'color' => 'amber', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'extra', 'name' => 'إضافية', 'unit' => 'days', 'has_balance' => true, 'requires_attachment' => false, 'approver_role' => 'supervisor', 'color' => 'emerald', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_attachments');
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('leave_ledger_entries');
        Schema::dropIfExists('leave_types');
    }
};
