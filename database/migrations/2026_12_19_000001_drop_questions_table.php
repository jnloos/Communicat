<?php

// The statistics page and its saved questions are gone; the study is evaluated from the
// study:export-turns archive. Tags, created by the same migration, stay.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('questions');
    }

    /** The table as it stood before; the rows are gone. */
    public function down(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 100)->nullable();
            $table->text('notes')->nullable();
            $table->json('definition')->nullable();
            $table->boolean('is_template')->default(false)->index();
            $table->timestamps();
            $table->unsignedInteger('position')->default(0);
        });
    }
};
