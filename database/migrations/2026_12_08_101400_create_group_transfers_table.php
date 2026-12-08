<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('from_group_id')->nullable()->constrained('work_groups')->restrictOnDelete();
            $table->foreignId('to_group_id')->constrained('work_groups')->restrictOnDelete();
            $table->date('effective_on');
            $table->string('reason', 500);
            $table->boolean('kept_personal_pattern')->default(false);
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->json('warnings')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'effective_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_transfers');
    }
};
