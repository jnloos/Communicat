<?php

// Thesis study, see docs/study.md. Runs go into one sidebar group per design cell now
// (WaveWriter::writeInstance), not into a group per wave, so the wave keeps no group.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_waves', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_group_id');
        });
    }

    public function down(): void
    {
        Schema::table('study_waves', function (Blueprint $table) {
            $table->foreignId('project_group_id')->nullable()->constrained()->nullOnDelete();
        });
    }
};
