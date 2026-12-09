<?php

// Thesis study, see docs/study.md. The schema does not depend on STUDY_MODULE.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_events', function (Blueprint $table) {
            // The run a park or give-up is about; no foreign key, the log outlives the run.
            $table->unsignedBigInteger('project_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('study_events', function (Blueprint $table) {
            $table->dropIndex(['project_id']);
            $table->dropColumn('project_id');
        });
    }
};
