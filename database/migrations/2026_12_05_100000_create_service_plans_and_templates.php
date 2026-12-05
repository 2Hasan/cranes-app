<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each crane can have several service plans of its own, and reusable templates
     * can be picked when adding one. The crane-wide service cycle moves into a plan.
     */
    public function up(): void
    {
        Schema::create('service_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->unsignedSmallInteger('interval_days')->nullable();
            $table->unsignedInteger('interval_km')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('service_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('crane_id')->constrained('cranes')->cascadeOnDelete();
            $table->foreignId('service_template_id')->nullable()->constrained('service_templates')->nullOnDelete();
            $table->string('name', 120);
            $table->unsignedSmallInteger('interval_days')->nullable();
            $table->unsignedInteger('interval_km')->nullable();
            $table->date('last_service_date')->nullable();
            $table->unsignedInteger('last_service_km')->nullable();
            $table->timestamps();
        });

        Schema::table('maintenance_records', function (Blueprint $table): void {
            $table->foreignId('service_plan_id')->nullable()->after('type')->constrained('service_plans')->nullOnDelete();
        });

        // Keeps the existing crane-wide cycle and its periodic services working as one plan.
        $cranes = DB::table('cranes')
            ->select(['id', 'service_interval_days', 'service_interval_km', 'last_service_date', 'last_service_km'])
            ->get();

        foreach ($cranes as $crane) {
            $hasPeriodicRecords = DB::table('maintenance_records')
                ->where('crane_id', $crane->id)
                ->where('type', 'periodic')
                ->exists();

            $hasCycle = $crane->service_interval_days !== null
                || $crane->service_interval_km !== null
                || $crane->last_service_date !== null
                || $crane->last_service_km !== null;

            if (! $hasCycle && ! $hasPeriodicRecords) {
                continue;
            }

            $planId = DB::table('service_plans')->insertGetId([
                'crane_id' => $crane->id,
                'name' => 'سيرفس دوري',
                'interval_days' => $crane->service_interval_days,
                'interval_km' => $crane->service_interval_km,
                'last_service_date' => $crane->last_service_date,
                'last_service_km' => $crane->last_service_km,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('maintenance_records')
                ->where('crane_id', $crane->id)
                ->where('type', 'periodic')
                ->update(['service_plan_id' => $planId]);
        }

        // A repair result only means something on a repair; older edits could leave one behind.
        DB::table('maintenance_records')
            ->where('type', '!=', 'repair')
            ->update(['repair_result' => null]);

        Schema::table('cranes', function (Blueprint $table): void {
            $table->dropColumn(['service_interval_days', 'service_interval_km', 'last_service_date', 'last_service_km']);
        });
    }

    public function down(): void
    {
        Schema::table('cranes', function (Blueprint $table): void {
            $table->unsignedSmallInteger('service_interval_days')->nullable();
            $table->unsignedInteger('service_interval_km')->nullable();
            $table->date('last_service_date')->nullable();
            $table->unsignedInteger('last_service_km')->nullable();
        });

        // Copies the first plan of each crane back onto the crane. Other plans are lost on rollback.
        $firstPlans = DB::table('service_plans')->orderBy('id')->get()->unique('crane_id');

        foreach ($firstPlans as $plan) {
            DB::table('cranes')
                ->where('id', $plan->crane_id)
                ->update([
                    'service_interval_days' => $plan->interval_days,
                    'service_interval_km' => $plan->interval_km,
                    'last_service_date' => $plan->last_service_date,
                    'last_service_km' => $plan->last_service_km,
                ]);
        }

        Schema::table('maintenance_records', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('service_plan_id');
        });

        Schema::dropIfExists('service_plans');
        Schema::dropIfExists('service_templates');
    }
};
