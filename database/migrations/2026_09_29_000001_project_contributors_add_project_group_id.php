<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * On the pivot row, so each user files a shared project in their own group (at most one).
     * nullOnDelete: projects fall back to ungrouped.
     */
    public function up(): void
    {
        Schema::table('project_contributors', function (Blueprint $table) {
            $table->foreignId('project_group_id')->nullable()->constrained('project_groups')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('project_contributors', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_group_id');
        });
    }
};
