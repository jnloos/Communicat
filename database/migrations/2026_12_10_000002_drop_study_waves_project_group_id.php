<?php

// Runs are grouped per design cell now, not per wave.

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
