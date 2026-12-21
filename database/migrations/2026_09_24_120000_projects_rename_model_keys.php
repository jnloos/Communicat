<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Renames provider keys to provider-model keys; run_config snapshots stay untouched.
 */
return new class extends Migration
{
    private const MAP = [
        'openai' => 'openai-gpt-5',
        'anthropic' => 'anthropic-opus-5',
        'gemini' => 'gemini-3.8-flash',
    ];

    public function up(): void
    {
        foreach (self::MAP as $old => $new) {
            DB::table('projects')->where('model', $old)->update(['model' => $new]);
        }
    }

    public function down(): void
    {
        foreach (self::MAP as $old => $new) {
            DB::table('projects')->where('model', $new)->update(['model' => $old]);
        }
    }
};
