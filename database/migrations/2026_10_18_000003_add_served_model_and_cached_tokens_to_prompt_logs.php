<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * model_served: model the response names; tokens_cached: cache-read input tokens.
     * NULL = not reported, never 0.
     */
    public function up(): void
    {
        Schema::table('prompt_logs', function (Blueprint $table) {
            $table->string('model_served')->nullable()->after('checkpoint');
            $table->unsignedInteger('tokens_cached')->nullable()->after('tokens_reasoning');
        });
    }

    public function down(): void
    {
        Schema::table('prompt_logs', function (Blueprint $table) {
            $table->dropColumn(['model_served', 'tokens_cached']);
        });
    }
};
