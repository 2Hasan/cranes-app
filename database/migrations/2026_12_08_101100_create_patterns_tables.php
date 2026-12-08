<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patterns', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('pattern_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pattern_id')->constrained('patterns')->restrictOnDelete();
            $table->unsignedInteger('version_no');
            $table->boolean('locked')->default(false);
            $table->timestamps();

            $table->unique(['pattern_id', 'version_no']);
        });

        Schema::create('pattern_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pattern_version_id')->constrained('pattern_versions')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->foreignId('shift_type_id')->nullable()->constrained('shift_types')->restrictOnDelete();
            $table->string('off_label', 40)->nullable();
            $table->timestamps();

            $table->unique(['pattern_version_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pattern_steps');
        Schema::dropIfExists('pattern_versions');
        Schema::dropIfExists('patterns');
    }
};
