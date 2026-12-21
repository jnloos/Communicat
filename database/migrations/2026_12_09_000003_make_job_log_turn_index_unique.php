<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LISTED = 50;

    /**
     * Stops two jobs writing the same turn. Existing duplicates abort the migration;
     * a person decides which row stays.
     */
    public function up(): void
    {
        $duplicates = DB::table('job_logs')
            ->whereNotNull('project_id')->whereNotNull('turn_index')
            ->groupBy('project_id', 'turn_index')
            ->havingRaw('count(*) > 1')
            ->orderBy('project_id')->orderBy('turn_index')
            ->limit(self::LISTED)
            ->selectRaw('project_id, turn_index, count(*) as copies')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException("job_logs holds duplicate (project_id, turn_index) pairs, nothing was changed. Resolve them by hand first (first {$duplicates->count()} shown):\n"
                .$duplicates->map(fn ($row) => "project_id={$row->project_id}, turn_index={$row->turn_index}, count={$row->copies}")->implode("\n"));
        }

        // Unique first, plain index second: on MySQL the project_id foreign key needs an index with project_id first at every moment.
        Schema::table('job_logs', function (Blueprint $table) {
            $table->unique(['project_id', 'turn_index'], 'job_logs_project_turn_unique');
            $table->dropIndex('job_logs_project_turn_index');
        });
    }

    public function down(): void
    {
        Schema::table('job_logs', function (Blueprint $table) {
            $table->index(['project_id', 'turn_index'], 'job_logs_project_turn_index');
            $table->dropUnique('job_logs_project_turn_unique');
        });
    }
};
