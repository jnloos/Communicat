<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Null falls back to config('discussion.*').
        Schema::table('projects', function (Blueprint $table) {
            $table->unsignedInteger('summarize_threshold')->nullable()->after('seed');
            $table->unsignedInteger('summarize_oldest')->nullable()->after('summarize_threshold');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['summarize_threshold', 'summarize_oldest']);
        });
    }
};
