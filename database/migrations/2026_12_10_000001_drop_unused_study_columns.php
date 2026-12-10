<?php

// Thesis study, see docs/study.md. Columns the engine no longer reads or writes: a wave's failure, its core
// hash (no wave rule compares cores any more) and the job log id of run_continued (Laravel attempts count now).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_waves', function (Blueprint $table) {
            $table->dropColumn(['failed_reason', 'failed_at', 'core_sha256']);
        });

        Schema::table('study_events', function (Blueprint $table) {
            $table->dropColumn('job_log_id');
        });
    }

    public function down(): void
    {
        Schema::table('study_waves', function (Blueprint $table) {
            $table->text('failed_reason')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('core_sha256', 64)->nullable();
        });

        Schema::table('study_events', function (Blueprint $table) {
            $table->unsignedBigInteger('job_log_id')->nullable();
        });
    }
};
