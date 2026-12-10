<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A question can carry an action the owner approves with one tap (e.g. open a project in
 * the SEO system): `action` names it, `action_data` holds what it needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->string('action', 40)->nullable()->after('why');
            $table->json('action_data')->nullable()->after('action');
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropColumn(['action', 'action_data']);
        });
    }
};
