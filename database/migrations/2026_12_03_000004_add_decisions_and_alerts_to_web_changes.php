<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** When a person decided a waiting change, and when the approvers and the owner were emailed about it. */
    public function up(): void
    {
        Schema::table('web_changes', function (Blueprint $table) {
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('alerted_at')->nullable();
            $table->timestamp('owner_alerted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('web_changes', fn (Blueprint $table) => $table->dropColumn(['decided_at', 'alerted_at', 'owner_alerted_at']));
    }
};
