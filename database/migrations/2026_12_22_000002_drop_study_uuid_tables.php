<?php

// A planned run is found again by its study tag and title, so the study needs no uuids.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('study_personas');
        Schema::dropIfExists('study_runs');
    }

    /** The tables come back empty; the uuids are gone. */
    public function down(): void
    {
        foreach (['study_runs' => 'project_id', 'study_personas' => 'expert_id'] as $name => $foreignKey) {
            Schema::create($name, function (Blueprint $table) use ($foreignKey) {
                $table->id();
                $table->foreignId($foreignKey)->unique()->constrained()->cascadeOnDelete();
                $table->uuid('uuid')->unique();
                $table->timestamps();
            });
        }
    }
};
