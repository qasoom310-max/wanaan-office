<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Agents may now think with different models (owner, 2026-12-12), so each run keeps the
 * model it used and its own cost: a month's spending stays right when models are mixed or
 * prices change. Every run before this one used Opus 5.5.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->string('model', 60)->nullable();
            $table->decimal('cost_usd', 10, 5)->default(0);
        });

        // Opus 5.5 at the prices of the day; web searches $0.01 each.
        DB::table('agent_runs')->update([
            'model' => 'claude-opus-5-5',
            'cost_usd' => DB::raw('(input_tokens * 4.0 + output_tokens * 20.0 + cache_write_tokens * 5.0 + cache_read_tokens * 0.2) / 1000000.0 + web_searches * 0.01'),
        ]);
    }

    public function down(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->dropColumn(['model', 'cost_usd']);
        });
    }
};
