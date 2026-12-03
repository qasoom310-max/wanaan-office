<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Pictures of the page before and after each website change, and why one is missing. */
    public function up(): void
    {
        Schema::table('web_changes', function (Blueprint $table) {
            $table->string('before_shot', 200)->nullable();
            $table->string('after_shot', 200)->nullable();
            $table->string('shot_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('web_changes', fn (Blueprint $table) => $table->dropColumn(['before_shot', 'after_shot', 'shot_note']));
    }
};
