<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 60);
            $table->time('starts_at');
            $table->time('ends_at');
            $table->string('color', 20)->default('teal');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();

        DB::table('shift_types')->insert([
            ['code' => 'day', 'name' => 'نهار', 'starts_at' => '07:00:00', 'ends_at' => '15:00:00', 'color' => 'amber', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'first_night', 'name' => 'أول ليل', 'starts_at' => '15:00:00', 'ends_at' => '23:00:00', 'color' => 'indigo', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'last_night', 'name' => 'آخر ليل', 'starts_at' => '23:00:00', 'ends_at' => '07:00:00', 'color' => 'slate', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_types');
    }
};
