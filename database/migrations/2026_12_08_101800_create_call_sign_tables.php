<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_signs', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('call_sign_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_group_id')->unique()->constrained('work_groups')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('call_sign_sequence_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('call_sign_sequence_id')->constrained('call_sign_sequences')->cascadeOnDelete();
            $table->foreignId('call_sign_id')->constrained('call_signs')->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->timestamps();

            $table->unique(['call_sign_sequence_id', 'position']);
        });

        Schema::create('employee_call_sign_pins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->unique()->constrained('employees')->restrictOnDelete();
            $table->foreignId('call_sign_id')->constrained('call_signs')->restrictOnDelete();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('call_sign_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('roster_entry_id')->unique()->constrained('roster_entries')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('call_sign_id')->constrained('call_signs')->restrictOnDelete();
            $table->foreignId('work_group_id')->constrained('work_groups')->restrictOnDelete();
            $table->date('work_date');
            $table->timestamp('committed_at');

            $table->index(['employee_id', 'committed_at']);
            $table->index(['work_group_id', 'committed_at']);
        });

        Schema::table('roster_entries', function (Blueprint $table) {
            $table->foreignId('call_sign_id')->nullable()->after('shift_type_id')->constrained('call_signs')->nullOnDelete();
        });

        $now = now();

        DB::table('call_signs')->insert([
            ['code' => 'س1', 'sort_order' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'ش2', 'sort_order' => 2, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'س4', 'sort_order' => 3, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'ش3', 'sort_order' => 4, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::table('roster_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('call_sign_id');
        });

        Schema::dropIfExists('call_sign_usages');
        Schema::dropIfExists('employee_call_sign_pins');
        Schema::dropIfExists('call_sign_sequence_items');
        Schema::dropIfExists('call_sign_sequences');
        Schema::dropIfExists('call_signs');
    }
};
