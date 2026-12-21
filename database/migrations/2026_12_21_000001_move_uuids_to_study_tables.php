<?php

// The uuid of projects and experts is the study's identity, so it moves into the study's own tables.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained()->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            $table->timestamps();
        });

        Schema::create('study_personas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expert_id')->unique()->constrained()->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            $table->timestamps();
        });

        $runIds = $this->taggedIds('App\Models\Project');
        $personaIds = array_values(array_unique([
            ...$this->taggedIds('App\Models\Expert'),
            ...DB::table('project_contributors')->where('contributor_type', 'App\Models\Expert')->whereIn('project_id', $runIds)->pluck('contributor_id')->all(),
            ...DB::table('job_logs')->whereIn('project_id', $runIds)->whereNotNull('expert_id')->distinct()->pluck('expert_id')->all(),
        ]));

        $this->copy('projects', 'study_runs', 'project_id', $runIds);
        $this->copy('experts', 'study_personas', 'expert_id', $personaIds);

        foreach (['projects', 'experts'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropUnique(['uuid']);
            });
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('uuid');
            });
        }
    }

    /** The core columns come back nullable; rows outside the study get no uuid. */
    public function down(): void
    {
        foreach (['projects', 'experts'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->uuid('uuid')->nullable();
            });
        }

        $this->copyBack('study_runs', 'project_id', 'projects');
        $this->copyBack('study_personas', 'expert_id', 'experts');

        foreach (['projects', 'experts'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->unique('uuid');
            });
        }

        Schema::dropIfExists('study_personas');
        Schema::dropIfExists('study_runs');
    }

    /** @return list<int> ids of the models of $type carrying the tag category named like config('study.tags.study') */
    private function taggedIds(string $type): array
    {
        $name = mb_strtolower(trim((string) config('study.tags.study', 'study')));

        return DB::table('taggables')
            ->join('tag_categories', 'tag_categories.id', '=', 'taggables.tag_category_id')
            ->where('taggables.taggable_type', $type)
            ->whereRaw('lower(trim(tag_categories.name)) = ?', [$name])
            ->distinct()
            ->pluck('taggables.taggable_id')
            ->all();
    }

    /** @param  list<int>  $ids */
    private function copy(string $from, string $to, string $foreignKey, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = DB::table($from)->whereIn('id', $chunk)->whereNotNull('uuid')->get(['id', 'uuid'])
                ->map(fn ($row) => [$foreignKey => $row->id, 'uuid' => $row->uuid, 'created_at' => now(), 'updated_at' => now()])
                ->all();
            DB::table($to)->insert($rows);
        }
    }

    private function copyBack(string $from, string $foreignKey, string $to): void
    {
        DB::table($from)->orderBy('id')->each(
            fn ($row) => DB::table($to)->where('id', $row->{$foreignKey})->update(['uuid' => $row->uuid])
        );
    }
};
