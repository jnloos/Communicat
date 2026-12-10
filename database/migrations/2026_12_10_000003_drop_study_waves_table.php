<?php

// Thesis study, see docs/study.md. Waves are gone: study:plan writes a scenario range straight from the
// manifest folder, the feed and study:verify read the runs by their study and scenario tags, and
// study:replace recomputes a run from the manifest folder as it is now.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('study_waves');
    }

    /** The table as it stood before; the rows are gone. */
    public function down(): void
    {
        Schema::create('study_waves', function (Blueprint $table) {
            $table->id();
            $table->string('study');
            $table->unsignedInteger('number');
            $table->unsignedInteger('first_scenario');
            $table->unsignedInteger('last_scenario');
            $table->longText('manifest');
            $table->string('manifest_sha256', 64);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
            $table->unique(['study', 'number']);
        });
    }
};
